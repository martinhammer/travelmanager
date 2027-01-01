import { describe, expect, it } from 'vitest'
import type { Booking, ReviewState } from '../../src/api'
import {
	bookingSpan,
	carFields,
	decodeHtmlEntities,
	flightSegmentFields,
	journeySegmentFields,
	formatDateTime,
	hotelFields,
	passengerLines,
	passesReviewFilter,
	restoreTarget,
	reviewActions,
} from '../../src/bookings'

const booking = (overrides: Partial<Booking> = {}): Booking => ({
	id: 1,
	tripId: null,
	type: 'flight',
	provider: 'SAS',
	bookingReference: 'ABC123',
	confirmationNumber: null,
	title: 'Trip',
	status: 'active',
	reviewState: 'draft',
	confidence: null,
	sourceMessageId: null,
	duplicateGroupId: null,
	details: {},
	startDate: null,
	endDate: null,
	createdAt: null,
	updatedAt: null,
	confirmedAt: null,
	...overrides,
})

describe('review transitions', () => {
	it('offers confirm and discard on a draft', () => {
		expect(reviewActions(booking({ reviewState: 'draft' }))).toEqual(['confirmed', 'discarded'])
	})

	it('offers archive and discard on a confirmed booking', () => {
		expect(reviewActions(booking({ reviewState: 'confirmed' }))).toEqual(['archived', 'discarded'])
	})

	it('offers only a way back from discarded and archived', () => {
		expect(reviewActions(booking({ reviewState: 'discarded' }))).toEqual(['draft'])
		expect(reviewActions(booking({ reviewState: 'archived' }))).toEqual(['confirmed'])
	})

	it('restores a discard into the draft queue even when the booking had been confirmed', () => {
		// Undoing a discard says the booking is worth another look, not that it is
		// right, so it goes back to the state that means "needs review".
		const wasConfirmed = booking({ reviewState: 'discarded', confirmedAt: '2026-07-01T10:00:00+00:00' })
		expect(restoreTarget(wasConfirmed)).toBe('draft')
	})

	it('restores an archived booking straight back to confirmed', () => {
		// Archiving is completion, not rejection: un-archiving must not demand
		// that you vouch for the booking a second time. It also keeps its trip,
		// which is only legal for a confirmed booking.
		expect(restoreTarget(booking({ reviewState: 'archived' }))).toBe('confirmed')
	})
})

describe('formatDateTime', () => {
	it('trims seconds and the T separator', () => {
		expect(formatDateTime('2026-08-28T17:30:00')).toBe('2026-08-28 17:30')
	})

	it('drops a midnight time (date-only value)', () => {
		expect(formatDateTime('2026-07-25T00:00:00')).toBe('2026-07-25')
	})

	it('returns an empty string for null/undefined', () => {
		expect(formatDateTime(null)).toBe('')
		expect(formatDateTime(undefined)).toBe('')
	})

	it('leaves unrecognised values untouched', () => {
		expect(formatDateTime('sometime next week')).toBe('sometime next week')
	})
})

describe('bookingSpan', () => {
	it('shows a range when the end date differs, one date when it does not', () => {
		expect(bookingSpan(booking({ startDate: '2026-07-25T08:35:00', endDate: '2026-07-28T11:00:00' })))
			.toBe('2026-07-25 → 2026-07-28')
		expect(bookingSpan(booking({ startDate: '2026-07-25T08:35:00', endDate: '2026-07-25T22:00:00' })))
			.toBe('2026-07-25')
		expect(bookingSpan(booking({ startDate: '2026-07-25T08:35:00', endDate: null })))
			.toBe('2026-07-25')
	})

	it('is empty without a start date, so the column renders a dash', () => {
		expect(bookingSpan(booking({ startDate: null }))).toBe('')
	})
})

describe('flightSegmentFields', () => {
	it('describes a leg with carrier, route and times', () => {
		expect(flightSegmentFields({
			carrier: 'DY',
			flightNumber: '1505',
			origin: 'Prague',
			destination: 'Oslo',
			departureLocal: '2026-08-09T21:55:00',
			departureTimezone: 'Europe/Prague',
			arrivalLocal: '2026-08-09T23:50:00',
		})).toEqual([
			{ label: 'Flight', value: 'DY 1505' },
			{ label: 'Origin', value: 'Prague' },
			{ label: 'Destination', value: 'Oslo' },
			{ label: 'Departure', value: '2026-08-09 21:55 (Europe/Prague)' },
			{ label: 'Arrival', value: '2026-08-09 23:50' },
		])
	})

	it('lists the seats by passenger once there are several', () => {
		const seats = [{ passenger: 'Ola', seat: '12A' }, { passenger: 'Kari', seat: '12B' }]
		expect(flightSegmentFields({ seat: '12A', seats })).toEqual([{ label: 'Seats', value: ['Ola: seat 12A', 'Kari: seat 12B'] }])
		expect(flightSegmentFields({ seat: '12A', seats: [] })).toEqual([{ label: 'Seat', value: '12A' }])
	})
})

describe('journeySegmentFields', () => {
	it('describes a rail leg in the words a ticket uses', () => {
		// Class and platform, not cabin and gate: same fact, different vocabulary,
		// which is why this is its own function rather than a shared one.
		expect(journeySegmentFields({
			carrier: 'Eurocity Direct',
			serviceNumber: '9567',
			origin: 'Bruxelles Midi',
			destination: 'Rotterdam Centraal',
			departureLocal: '2026-09-01T17:49:00',
			arrivalLocal: '2026-09-01T19:17:00',
			fareClass: '2nd Class',
			seats: [{ passenger: null, coach: '4', seat: '61' }],
		})).toEqual([
			{ label: 'Service', value: 'Eurocity Direct 9567' },
			{ label: 'Origin', value: 'Bruxelles Midi' },
			{ label: 'Destination', value: 'Rotterdam Centraal' },
			{ label: 'Departure', value: '2026-09-01 17:49' },
			{ label: 'Arrival', value: '2026-09-01 19:17' },
			{ label: 'Class', value: '2nd Class' },
			{ label: 'Seats', value: ['Coach 4, seat 61'] },
		])
	})

	it('names who sits where, because a leg has a seat per passenger', () => {
		// The Eurostar case: two travellers, and the outbound and return put them
		// in different coaches. A single seat field per leg keeps one of four.
		expect(journeySegmentFields({
			carrier: 'Eurostar',
			origin: 'Brussels Midi / Zuid',
			destination: "London St Pancras Int'l",
			departureLocal: '2025-10-24T17:56:00',
			seats: [
				{ passenger: 'Martin Hammer', coach: '8', seat: '18' },
				{ passenger: 'Najiba Ramly', coach: '8', seat: '17' },
			],
		}).at(-1)).toEqual({
			label: 'Seats',
			value: ['Martin Hammer: coach 8, seat 18', 'Najiba Ramly: coach 8, seat 17'],
		})
	})

	it('still reads a leg stored before seats were per passenger', () => {
		expect(journeySegmentFields({ departureLocal: '2026-09-01T17:49:00', coach: '4', seat: '61' }).at(-1))
			.toEqual({ label: 'Seats', value: ['Coach 4, seat 61'] })
	})

	it('says nothing about seats when the ticket reserved none', () => {
		expect(journeySegmentFields({ carrier: 'InterCity', departureLocal: '2026-09-01T19:35:00' })
			.some((f) => f.label === 'Seats')).toBe(false)
	})

	it('omits what a coach ticket does not state', () => {
		// The Easybook sample gives no arrival time at all.
		expect(journeySegmentFields({
			carrier: 'Perdana Express',
			origin: 'Terminal Shahab Perdana',
			destination: 'Terminal Bas Kuala Besut',
			departureLocal: '2026-09-06T22:00:00',
			seats: [
				{ passenger: 'Najiba Ramly', seat: '7B' },
				{ passenger: 'Martin Hammer', seat: '7C' },
			],
		})).toEqual([
			{ label: 'Service', value: 'Perdana Express' },
			{ label: 'Origin', value: 'Terminal Shahab Perdana' },
			{ label: 'Destination', value: 'Terminal Bas Kuala Besut' },
			{ label: 'Departure', value: '2026-09-06 22:00' },
			{ label: 'Seats', value: ['Najiba Ramly: seat 7B', 'Martin Hammer: seat 7C'] },
		])
	})
})

describe('carFields', () => {
	it('describes supplier, car and pickup/dropoff', () => {
		expect(carFields({
			supplier: 'Holiday Autos',
			rentalCompany: 'Europcar',
			carType: 'Compact - VW Golf or similar',
			carFeatures: ['automatic', 'air conditioning'],
			driver: { name: 'Jane Doe' },
			pickup: { location: 'Gran Canaria - Airport', local: '2026-06-24T18:00:00' },
			dropoff: { location: 'Gran Canaria - Airport', local: '2026-06-28T12:30:00' },
		})).toEqual([
			{ label: 'Supplier', value: 'Holiday Autos' },
			{ label: 'Rental company', value: 'Europcar' },
			{ label: 'Car type', value: 'Compact - VW Golf or similar' },
			{ label: 'Features', value: 'automatic, air conditioning' },
			{ label: 'Driver', value: 'Jane Doe' },
			{ label: 'Pick-up', value: 'Gran Canaria - Airport' },
			{ label: 'Pick-up time', value: '2026-06-24 18:00' },
			{ label: 'Drop-off', value: 'Gran Canaria - Airport' },
			{ label: 'Drop-off time', value: '2026-06-28 12:30' },
		])
	})
})

describe('hotelFields', () => {
	it('describes property, dates, room and guests', () => {
		expect(hotelFields({
			propertyName: 'Hotel Sol',
			checkIn: { local: '2026-07-25T15:00:00' },
			checkOut: { local: '2026-07-28T11:00:00' },
			roomType: 'Double',
			numberOfRooms: 1,
			guests: [{ name: 'Jane Doe' }, { name: 'John Doe' }],
		})).toEqual([
			{ label: 'Property', value: 'Hotel Sol' },
			{ label: 'Check-in', value: '2026-07-25 15:00' },
			{ label: 'Check-out', value: '2026-07-28 11:00' },
			{ label: 'Room', value: 'Double' },
			{ label: 'Rooms', value: '1' },
			{ label: 'Guests', value: 'Jane Doe, John Doe' },
		])
	})
})

describe('passengerLines', () => {
	it('appends frequent flyer and baggage in parentheses', () => {
		expect(passengerLines({
			passengers: [
				{ name: 'Jane Doe', frequentFlyer: 'SK123', baggage: '1x23kg' },
				{ name: 'John Doe' },
			],
		})).toEqual(['Jane Doe (FF SK123, bag 1x23kg)', 'John Doe'])
	})

	it('shows a seat the model put on the passenger rather than dropping it', () => {
		// Off-schema — seats belong to the leg — but a coach email prints them in
		// the passenger block, and a silent omission is worse than an odd place.
		expect(passengerLines({ passengers: [{ name: 'Martin Hammer', seat: '25' }] }))
			.toEqual(['Martin Hammer (seat 25)'])
	})

	it('shows the ticket number a rail or coach passenger travels on', () => {
		expect(passengerLines({
			passengers: [{ name: 'Najiba Ramly', ticketNumber: 'EP26090008586' }],
		})).toEqual(['Najiba Ramly (ticket EP26090008586)'])
	})

	it('is empty when there are no passengers', () => {
		expect(passengerLines({})).toEqual([])
	})
})

describe('decodeHtmlEntities', () => {
	it('decodes named entities', () => {
		expect(decodeHtmlEntities('Smith &amp; Co &mdash; Sebie&apos;s birthday')).toBe('Smith & Co — Sebie\'s birthday')
	})

	it('decodes decimal and hex numeric refs', () => {
		expect(decodeHtmlEntities('Sebie&#39;s birthday')).toBe('Sebie\'s birthday')
		expect(decodeHtmlEntities('Sebie&#x27;s birthday')).toBe('Sebie\'s birthday')
	})

	it('leaves plain text and unknown refs untouched', () => {
		expect(decodeHtmlEntities('August Norway trip')).toBe('August Norway trip')
		expect(decodeHtmlEntities('Rock &amp; Roll &unknown; test')).toBe('Rock & Roll &unknown; test')
	})

	it('leaves a reference beyond Unicode as written rather than throwing', () => {
		// fromCodePoint throws a RangeError above U+10FFFF, and this runs inside
		// every label, so one such title used to take down the view reading it.
		expect(decodeHtmlEntities('Hotel &#x110000; &#1114112; &#39;s')).toBe('Hotel &#x110000; &#1114112; \'s')
	})

	it('resolves double-encoded entities (e.g. "&amp;#39;")', () => {
		expect(decodeHtmlEntities('August Norway Sebie&amp;#39;s birthday')).toBe('August Norway Sebie\'s birthday')
	})
})

describe('passesReviewFilter', () => {
	it('agrees with the server on every chip', () => {
		const passing = (reviewState: ReviewState, duplicate = false, update = false): string[] =>
			['all', 'review', 'settled', 'put_away']
				.filter((filter) => passesReviewFilter(filter, booking({ reviewState }), duplicate, update))

		expect(passing('draft')).toEqual(['all', 'review'])
		expect(passing('draft', true)).toEqual(['all', 'review'])
		expect(passing('confirmed')).toEqual(['all', 'settled'])
		expect(passing('confirmed', true)).toEqual(['all', 'review'])
		expect(passing('confirmed', false, true)).toEqual(['all', 'review'])
		expect(passing('draft', true, true)).toEqual(['all', 'review'])
		expect(passing('archived')).toEqual(['all', 'put_away'])
		expect(passing('discarded')).toEqual(['all', 'put_away'])
	})
})
