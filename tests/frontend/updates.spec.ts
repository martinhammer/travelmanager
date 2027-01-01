import { describe, expect, it } from 'vitest'
import type { Booking, JourneySegment, UpdateChange, UpdateState } from '../../src/api'
import { shownUpdate, updateRows, updateState } from '../../src/updates'

// All names, references and ticket numbers are made up.

const flight = (more: Partial<JourneySegment> = {}): JourneySegment => ({
	carrier: 'KLM',
	flightNumber: 'KL 1234',
	origin: 'Amsterdam',
	destination: 'Lisbon',
	departureLocal: '2027-01-03T10:05:00',
	arrivalLocal: '2027-01-03T12:55:00',
	...more,
})
const back = flight({ flightNumber: 'KL 1235', origin: 'Lisbon', destination: 'Amsterdam', departureLocal: '2027-01-08T13:00:00', arrivalLocal: '2027-01-08T16:00:00' })

type Shown = Pick<Booking, 'type' | 'status' | 'reviewState' | 'details'>
const journey = (segments: JourneySegment[], more: Partial<Shown> = {}): Shown =>
	({ type: 'flight', status: 'active', reviewState: 'confirmed', details: { segments }, ...more }) as Shown

const field = (path: string, before: unknown, after: unknown, replacedAt?: string): UpdateChange =>
	({ kind: 'field', path, before, after, ...(replacedAt ? { replacedAt } : {}) })

/** Each row as one line: "subject | label seat (leg) | now | proposed", and "replaced" where it is. */
const lines = (booking: Shown, changes: UpdateChange[], replaced: UpdateChange[] = []): string[] =>
	updateRows(booking, { changes, replaced, token: 'x' }).map((row) => [
		row.subject === null ? '' : row.subject.name ?? `#${row.subject.number}`,
		[row.label, row.seat, row.leg].filter(Boolean).join(' '),
		row.now ?? '—',
		row.proposed ?? '—',
		...(row.replacedAt === null ? [] : ['replaced']),
	].join(' | '))

describe('updateRows', () => {
	it('shows changed times and a new seat in the order of the fields', () => {
		expect(lines(journey([flight()]), [
			field('segments.0.seat', null, '14C'),
			field('segments.0.arrivalLocal', '2027-01-03T12:55:00', '2027-01-03T14:30:00'),
			field('segments.0.departureLocal', '2027-01-03T10:05:00', '2027-01-03T11:40:00'),
		])).toEqual([
			' | Departure | 2027-01-03 10:05 | 2027-01-03 11:40',
			' | Arrival | 2027-01-03 12:55 | 2027-01-03 14:30',
			' | Seat | — | 14C',
		])
	})

	it('names the leg when there are several, but not below its Flight row', () => {
		expect(lines(journey([flight(), back]), [
			field('segments.1.departureLocal', back.departureLocal, '2027-01-08T14:00:00'),
		])).toEqual(['KLM KL 1235 | Departure | 2027-01-08 13:00 | 2027-01-08 14:00'])
		expect(lines(journey([flight(), back]), [
			field('segments.1.departureLocal', back.departureLocal, '2027-01-08T14:00:00'),
			field('segments.1.flightNumber', 'KL 1235', 'KL 1237'),
		])).toEqual([
			' | Flight | KLM KL 1235 | KLM KL 1237',
			' | Departure | 2027-01-08 13:00 | 2027-01-08 14:00',
		])
		expect(lines(journey([flight(), { origin: 'Lisbon' }]), [field('segments.1.gate', null, 'B4')]))
			.toEqual(['#2 | Gate | — | B4'])
	})

	it('pairs the legs of a reroute, and adds what is left over', () => {
		const first = flight({ flightNumber: 'KL 1', destination: 'Paris', arrivalLocal: '2027-01-03T11:20:00' })
		const second = flight({ flightNumber: 'KL 2', origin: 'Paris', departureLocal: '2027-01-03T12:15:00', arrivalLocal: '2027-01-03T14:40:00' })
		const there: UpdateChange = { kind: 'replace_legs', path: 'segments.0-0', before: [flight()], after: [first, second] }
		expect(lines(journey([flight(), back]), [there])).toEqual([
			' | Flight | KLM KL 1234 | KLM KL 1',
			' | Destination | Lisbon | Paris',
			' | Arrival | 2027-01-03 12:55 | 2027-01-03 11:20',
			' | Flight new | — | KLM KL 2 Paris → Lisbon, 2027-01-03 12:15 – 14:40',
		])
		expect(lines(journey([first, second]), [{ ...there, path: 'segments.0-1', before: [first, second], after: [flight()] }])).toEqual([
			' | Flight | KLM KL 1 | KLM KL 1234',
			' | Destination | Paris | Lisbon',
			' | Arrival | 2027-01-03 11:20 | 2027-01-03 12:55',
			' | Flight removed | KLM KL 2 Paris → Lisbon, 2027-01-03 12:15 – 14:40 | —',
		])
	})

	it('gives an overnight arrival its day', () => {
		const leg = flight({ arrivalLocal: '2027-01-04T01:10:00' })
		expect(lines(journey([flight()]), [{ kind: 'add_leg', path: 'segments.1', before: null, after: leg }]))
			.toEqual([' | Flight new | — | KLM KL 1234 Amsterdam → Lisbon, 2027-01-03 10:05 – 2027-01-04 01:10'])
	})

	it('shows a cancelled booking as its Status field does, and a cancelled leg by name', () => {
		const cancel: UpdateChange = { kind: 'cancel_booking', path: 'status', before: 'active', after: 'cancelled' }
		expect(lines(journey([flight()]), [cancel])).toEqual([' | Status | Confirmed | Cancelled'])
		expect(lines(journey([flight()], { reviewState: 'draft' }), [cancel])).toEqual([' | Status | Draft | Cancelled'])
		expect(lines(journey([flight(), back]), [{ kind: 'cancel_leg', path: 'segments.1.cancelled', before: null, after: true }]))
			.toEqual(['KLM KL 1235 | Status | Scheduled | Cancelled'])
	})

	it('words an added passenger as the panel does, and names one of several', () => {
		const details = { passengers: [{ name: 'Ola Nordmann' }, { name: 'Kari Nordmann' }], segments: [] }
		expect(lines(journey([], { details }), [
			{ kind: 'add_passenger', path: 'passengers.2', before: null, after: { name: 'Per Nordmann', ticketNumber: '0001' } },
			field('passengers.1.baggage', '1PC', '2PC'),
			field('passengers.0.name', 'Ola Nordmann', 'Ole Nordmann'),
		])).toEqual([
			' | Passengers | — | Per Nordmann (ticket 0001)',
			'Kari Nordmann | Baggage | 1PC | 2PC',
			' | Name | Ola Nordmann | Ole Nordmann',
		])
	})

	it('shows one row when a second traveller gets a seat and the first one moves onto the list', () => {
		const booking = journey([flight({ seat: '12A' })])
		const seats = [{ passenger: 'Ola Nordmann', seat: '12A' }, { passenger: 'Kari Nordmann', seat: '12B' }]
		const moved = [field('segments.0.seat', '12A', null), field('segments.0.seats.0', null, seats[0])]
		expect(lines(booking, [...moved, field('segments.0.seats.1', null, seats[1])]))
			.toEqual([' | Seat | — | Kari Nordmann: seat 12B'])
		// Whose seat it is, when that is all there is to say.
		expect(lines(booking, moved)).toEqual([' | Seat 12A | — | Ola Nordmann'])
		expect(lines(journey([flight({ seats })]), [field('segments.0.seats.1.seat', '12B', '14B')]))
			.toEqual([' | Seat | Kari Nordmann: seat 12B | Kari Nordmann: seat 14B'])
	})

	it('shows what a newer email decided, apart from what is made', () => {
		const at = '2026-12-19T00:00:00+00:00'
		expect(lines(
			journey([flight({ seat: '14C', arrivalLocal: '2027-01-03T14:30:00' })]),
			[field('segments.0.seat', '14C', '21A')],
			[field('segments.0.arrivalLocal', '2027-01-03T14:30:00', '2027-01-03T13:20:00', at), field('segments.0.seats.3', null, { seat: '9F' }, at)],
		)).toEqual([
			' | Arrival | 2027-01-03 14:30 | 2027-01-03 13:20 | replaced',
			' | Seat | — | 9F | replaced',
			' | Seat | 14C | 21A',
		])
	})

	it('shows whose seat a newer email decided, where the seat is not on a list yet', () => {
		expect(lines(journey([flight({ seat: '12A' })]), [], [
			field('segments.0.seats.0.passenger', null, 'Ola Nordmann', '2026-12-19T00:00:00+00:00'),
		])).toEqual([' | Seat 12A | — | Ola Nordmann | replaced'])
	})

	it('never shows a timezone by itself', () => {
		const time = field('segments.0.departureLocal', '2027-01-03T10:05:00', '2027-01-03T11:40:00')
		expect(lines(journey([flight()]), [
			time,
			field('segments.0.departureTimezone', null, 'Europe/Amsterdam'),
			field('segments.0.arrivalTimezone', null, 'Europe/Lisbon'),
		])).toEqual([' | Departure | 2027-01-03 10:05 | 2027-01-03 11:40 (Europe/Amsterdam)'])
	})

	it('shows a field the type does not usually have', () => {
		expect(lines(journey([flight()]), [field('segments.0.platform', null, '4')])).toEqual([' | Platform | — | 4'])
	})

	it('covers a car and a stay', () => {
		const car = journey([], { type: 'car_rental', details: { pickup: { local: '2027-01-03T10:00:00', location: 'Lisbon' } } })
		expect(lines(car, [
			field('pickup.local', '2027-01-03T10:00:00', '2027-01-03T12:00:00'),
			field('provider', null, 'Avis'),
			field('driver.name', null, 'Ola Nordmann'),
			field('carFeatures', null, ['GPS', 'Winter tyres']),
		])).toEqual([
			' | Supplier | — | Avis',
			' | Features | — | GPS, Winter tyres',
			' | Driver | — | Ola Nordmann',
			' | Pick-up time | 2027-01-03 10:00 | 2027-01-03 12:00',
		])
		const stay = journey([], { type: 'accommodation', details: { guests: [{ name: 'Ola Nordmann' }] } })
		expect(lines(stay, [
			field('numberOfRooms', 1, 2),
			{ kind: 'add_passenger', path: 'guests.1', before: null, after: { name: 'Kari Nordmann' } },
		])).toEqual([' | Rooms | — | 2', ' | Guests | — | Kari Nordmann'])
	})

	it('leaves the booking as it is', () => {
		const booking = journey([flight()])
		const before = JSON.stringify(booking)
		lines(booking, [field('segments.0.seat', null, '14C')], [field('segments.0.gate', null, 'B1', '2026-12-19T00:00:00+00:00')])
		expect(JSON.stringify(booking)).toBe(before)
	})
})

describe('shownUpdate', () => {
	const pending = [4, 7, 9].map((id) => ({ id, message: { id: id * 10, subject: null } }))

	it('opens on the oldest, or on the email the user came from', () => {
		expect(shownUpdate(pending, null, null)).toBe(0)
		expect(shownUpdate(pending, null, 70)).toBe(1)
		expect(shownUpdate(pending, null, 999)).toBe(0)
	})

	it('stays where the user went, until that one is decided', () => {
		expect(shownUpdate(pending, 9, 70)).toBe(2)
		expect(shownUpdate(pending.slice(0, 2), 9, null)).toBe(0)
		expect(shownUpdate([], 9, 70)).toBe(-1)
	})
})

describe('updateState', () => {
	const of = (...states: UpdateState[]) => updateState(states.map((state) => ({ state })))

	it('is the first of pending, applied and rejected that the email has', () => {
		expect(of('rejected', 'applied', 'pending')).toBe('pending')
		expect(of('rejected', 'applied')).toBe('applied')
		expect(of('rejected', 'rejected')).toBe('rejected')
		expect(of()).toBeNull()
	})
})
