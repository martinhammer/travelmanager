import type {
	Booking,
	BookingDetails,
	BookingUpdate,
	JourneySegment,
	Passenger,
	SeatAssignment,
	UpdateChange,
	UpdateState,
	WhenWhere,
} from './api'
import type { SegmentField } from './bookings'
import {
	carFields,
	flightSegmentFields,
	formatDateTime,
	hotelFields,
	journeySegmentFields,
	passengerLines,
	seatLines,
} from './bookings'

/**
 * What a proposed update would change, as the rows of the card's table.
 *
 * A row is found by wording a leg (or a car, or a stay) as the panel does, once as
 * it is and once as it would be, and keeping what differs. So the card says
 * "Flight" and "Departure" exactly where the fields below it do. Labels and the
 * words for a status are English source strings, as in bookings.ts.
 */

/** What a row is about, when the booking has several: a leg or a passenger. */
export interface RowSubject {
	kind: 'leg' | 'passenger'
	/** Null when the email gave none; it is then known by its number. */
	name: string | null
	number: number
}

export interface UpdateRow {
	label: string
	subject: RowSubject | null
	/** The seat a "Seat" row is about, when what changes is who sits there. */
	seat: string | null
	/** A whole leg that comes or goes, instead of one field. */
	leg: 'new' | 'removed' | null
	now: string | null
	proposed: string | null
	/** Set when a newer email decided this, so that it is shown but not made. */
	replacedAt: string | null
}

type Shown = Pick<Booking, 'type' | 'status' | 'reviewState' | 'details'>

const HEADER_LABELS: Record<string, string> = {
	status: 'Status',
	provider: 'Provider',
	bookingReference: 'Booking reference',
	confirmationNumber: 'Confirmation number',
}

const PERSON_LABELS: Record<string, string> = {
	name: 'Name',
	frequentFlyer: 'Frequent flyer number',
	ticketNumber: 'Ticket number',
	seat: 'Seat',
	baggage: 'Baggage',
}

/** The order the panel shows the fields of a leg, a car and a stay in. */
const ORDER = [
	'Status', 'Flight', 'Service', 'Operated by', 'Origin', 'Destination', 'Departure', 'Arrival',
	'Cabin', 'Class', 'Seat', 'Terminal', 'Gate', 'Platform',
	'Supplier', 'Rental company', 'Car type', 'Features', 'Driver', 'Pick-up', 'Pick-up time', 'Drop-off', 'Drop-off time',
	'Property', 'Address', 'Check-in', 'Check-out', 'Room', 'Board', 'Rooms',
	'Sold by',
]

const rank = (label: string): number => {
	const at = ORDER.indexOf(label)
	return at === -1 ? ORDER.length : at
}

const inOrder = (rows: UpdateRow[]): UpdateRow[] => rows.sort((a, b) => rank(a.label) - rank(b.label))

const row = (label: string, now: string | null, proposed: string | null, more: Partial<UpdateRow> = {}): UpdateRow => ({
	label,
	subject: null,
	seat: null,
	leg: null,
	now: now || null,
	proposed: proposed || null,
	replacedAt: null,
	...more,
})

const text = (value: unknown): string | null =>
	typeof value === 'string' || typeof value === 'number' ? String(value) : null

// The details may be a reactive proxy, which structuredClone refuses.
const copy = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T

const withValue = (into: object, path: string, value: unknown): void => {
	const keys = path.split('.')
	const last = keys.pop() ?? ''
	let at = into as Record<string, unknown>
	keys.forEach((key, i) => {
		if (typeof at[key] !== 'object' || at[key] === null) {
			at[key] = /^\d+$/.test(keys[i + 1] ?? last) ? [] : {}
		}
		at = at[key] as Record<string, unknown>
	})
	at[last] = value
}

const differing = (before: SegmentField[], after: SegmentField[]): UpdateRow[] => {
	const valueOf = (fields: SegmentField[], label: string): string | null => {
		const value = fields.find((field) => field.label === label)?.value ?? null
		return Array.isArray(value) ? value.join(', ') : value
	}
	return [...new Set([...before, ...after].map((field) => field.label))]
		.map((label) => row(label, valueOf(before, label), valueOf(after, label)))
		.filter((found) => found.now !== found.proposed)
}

/* ------------------------------------------------------------------- legs */

const legName = (leg: JourneySegment): string | null =>
	[leg.carrier, leg.flightNumber ?? leg.serviceNumber].filter(Boolean).join(' ') || null

/**
 * A leg's fields but for its seats. With those its type does not name, which an
 * email may give all the same: what is applied has to be seen.
 * @param type the booking's type
 * @param leg the leg to describe
 */
const legFields = (type: string, leg: JourneySegment): SegmentField[] => {
	const bare = { ...leg, seat: null, coach: null, seats: [] }
	const extras: [string, string | null | undefined][] = type === 'flight'
		? [['Class', leg.fareClass], ['Platform', leg.platform]]
		: [['Operated by', leg.operatingCarrier], ['Cabin', leg.cabinClass], ['Terminal', leg.terminal], ['Gate', leg.gate]]
	return [
		...(type === 'flight' ? flightSegmentFields(bare) : journeySegmentFields(bare)),
		...extras.flatMap(([label, value]) => value ? [{ label, value }] : []),
	]
}

const seatsOf = (leg: JourneySegment): SeatAssignment[] => {
	if (leg.seats?.length) {
		return leg.seats
	}
	return leg.seat || leg.coach ? [{ passenger: null, coach: leg.coach, seat: leg.seat }] : []
}

const seatText = (seat: SeatAssignment): string | null =>
	!seat.passenger && !seat.coach ? seat.seat ?? null : seatLines({ seats: [seat] })[0] ?? null

const seatRows = (before: JourneySegment, after: JourneySegment): UpdateRow[] => {
	const [old, next] = [seatsOf(before), seatsOf(after)]
	// A single seat goes onto the list when a second traveller gets one. That it
	// now has a name is only worth a row when it is all that happens.
	const isMove = old.length > 0 && !before.seats?.length && !!after.seats?.length
	const rows: UpdateRow[] = []
	const named: UpdateRow[] = []
	for (let i = 0; i < Math.max(old.length, next.length); i++) {
		const [was, is] = [old[i], next[i]]
		if (was && is && (was.seat ?? null) === (is.seat ?? null) && (was.coach ?? null) === (is.coach ?? null)) {
			if ((was.passenger ?? null) !== (is.passenger ?? null)) {
				(isMove ? named : rows).push(row('Seat', was.passenger ?? null, is.passenger ?? null, { seat: is.seat ?? is.coach ?? null }))
			}
			continue
		}
		rows.push(row('Seat', was ? seatText(was) : null, is ? seatText(is) : null))
	}
	// A seat that only this same update would add has nothing to compare with yet.
	const said = rows.filter((entry) => entry.now !== null || entry.proposed !== null)
	return said.length > 0 ? said : named
}

/**
 * A timezone is never shown by itself: where the time stays, so does its zone.
 * @param type the booking's type
 * @param before the leg as it is
 * @param after the leg as it would be
 */
const legRows = (type: string, before: JourneySegment, after: JourneySegment): UpdateRow[] => {
	const next = { ...after }
	if (next.departureLocal === before.departureLocal) {
		next.departureTimezone = before.departureTimezone
	}
	if (next.arrivalLocal === before.arrivalLocal) {
		next.arrivalTimezone = before.arrivalTimezone
	}
	return [...differing(legFields(type, before), legFields(type, next)), ...seatRows(before, next)]
}

/**
 * Say which leg each row is about, except below the row that says which flight it is.
 * @param rows one leg's, in order
 * @param subject the leg, or null when the booking has only the one
 */
const about = (rows: UpdateRow[], subject: RowSubject | null): UpdateRow[] => {
	let isNamed = false
	return rows.map((entry) => {
		isNamed ||= entry.label === 'Flight' || entry.label === 'Service'
		return isNamed || entry.subject !== null ? entry : { ...entry, subject }
	})
}

const wholeLeg = (leg: JourneySegment): string => {
	const departure = formatDateTime(leg.departureLocal)
	const arrival = formatDateTime(leg.arrivalLocal)
	const day = departure.slice(0, 10)
	const times = [departure, arrival.startsWith(`${day} `) ? arrival.slice(11) : arrival].filter(Boolean).join(' – ')
	const route = [leg.origin, leg.destination].filter(Boolean).join(' → ')
	return [[legName(leg), route].filter(Boolean).join(' '), times].filter(Boolean).join(', ')
}

const legsOf = (value: unknown): JourneySegment[] => Array.isArray(value) ? value as JourneySegment[] : []

const allLegRows = (booking: Shown, changes: UpdateChange[]): UpdateRow[] => {
	const legs = legsOf(booking.details.segments)
	const subjectOf = (leg: JourneySegment, index: number): RowSubject => ({ kind: 'leg', name: legName(leg), number: index + 1 })
	const groups: { at: number, rows: UpdateRow[] }[] = []
	const ofLeg = new Map<number, { change: UpdateChange, key: string }[]>()

	for (const change of changes) {
		const match = change.path.match(/^segments\.(\d+)(?:-\d+)?(?:\.(.+))?$/)
		if (match === null) {
			continue
		}
		const at = Number(match[1])
		const replacedAt = change.replacedAt ?? null
		if (change.kind === 'replace_legs') {
			const [old, next] = [legsOf(change.before), legsOf(change.after)]
			const rows = old.flatMap((leg, i) => i < next.length
				? about(inOrder(legRows(booking.type, leg, next[i])), legs.length > 1 ? subjectOf(leg, at + i) : null)
				: [row('Flight', wholeLeg(leg), null, { leg: 'removed' })])
			rows.push(...next.slice(old.length).map((leg) => row('Flight', null, wholeLeg(leg), { leg: 'new' })))
			groups.push({ at, rows: rows.map((entry) => ({ ...entry, replacedAt })) })
		} else if (change.kind === 'add_leg') {
			groups.push({ at, rows: [row('Flight', null, wholeLeg((change.after ?? {}) as JourneySegment), { leg: 'new', replacedAt })] })
		} else {
			ofLeg.set(at, [...ofLeg.get(at) ?? [], { change, key: match[2] ?? '' }])
		}
	}

	for (const [at, entries] of ofLeg) {
		const leg = legs[at] ?? {}
		const subject = subjectOf(leg, at)
		const rows: UpdateRow[] = []
		const next = copy(leg)
		for (const { change, key } of entries) {
			const replacedAt = change.replacedAt ?? null
			if (change.kind === 'cancel_leg') {
				rows.push(row('Status', 'Scheduled', 'Cancelled', { subject, replacedAt }))
			} else if (replacedAt === null) {
				withValue(next, key, change.after)
			} else if (/^seats\.\d+$/.test(key)) {
				rows.push(row('Seat', null, seatText((change.after ?? {}) as SeatAssignment), { replacedAt }))
			} else {
				// By itself: it is not made, so it must not show in the rows that are.
				const instead = copy(leg)
				if (key.startsWith('seats.') && !instead.seats?.length) {
					// Said of the seat as it would be on the list.
					instead.seats = copy(seatsOf(leg))
				}
				withValue(instead, key, change.after)
				rows.push(...legRows(booking.type, leg, instead).map((entry) => ({ ...entry, replacedAt })))
			}
		}
		rows.push(...legRows(booking.type, leg, next))
		groups.push({ at, rows: about(inOrder(rows), legs.length > 1 ? subject : null) })
	}

	return groups.sort((a, b) => a.at - b.at).flatMap((group) => group.rows)
}

/* --------------------------------------------------------- everything else */

const headerRows = (booking: Shown, changes: UpdateChange[]): UpdateRow[] => {
	const capital = (value: string): string => value.charAt(0).toUpperCase() + value.slice(1)
	return Object.entries(HEADER_LABELS).flatMap(([path, label]) =>
		changes.filter((change) => change.path === path).map((change) => {
			const replacedAt = change.replacedAt ?? null
			if (path === 'status') {
				// As the Status field reads: an active booking shows what the user decided.
				const now = booking.status === 'active' ? booking.reviewState : booking.status
				return row(label, capital(now), capital(text(change.after) ?? ''), { replacedAt })
			}
			return row(path === 'provider' && booking.type === 'car_rental' ? 'Supplier' : label,
				text(change.before), text(change.after), { replacedAt })
		}))
}

const peopleRows = (booking: Shown, changes: UpdateChange[]): UpdateRow[] =>
	changes.flatMap((change) => {
		const match = change.path.match(/^(passengers|guests)\.(\d+)(?:\.(.+))?$/)
		if (match === null) {
			return []
		}
		const [, list, index, key] = match
		const replacedAt = change.replacedAt ?? null
		if (key === undefined) {
			const [line] = passengerLines({ passengers: [(change.after ?? {}) as Passenger] })
			return [row(list === 'guests' ? 'Guests' : 'Passengers', null, line ?? null, { replacedAt })]
		}
		const people = (list === 'guests' ? booking.details.guests : booking.details.passengers) ?? []
		const subject: RowSubject | null = people.length > 1 && key !== 'name'
			? { kind: 'passenger', name: people[Number(index)]?.name ?? null, number: Number(index) + 1 }
			: null
		return [row(PERSON_LABELS[key] ?? key, text(change.before), text(change.after), { subject, replacedAt })]
	})

/**
 * A car, a stay, or what a journey says besides its people and legs.
 * @param type the booking's type
 * @param details its details
 */
const detailFields = (type: string, details: BookingDetails): SegmentField[] => {
	switch (type) {
	case 'car_rental':
		return carFields(details)
	case 'accommodation':
		return hotelFields({ ...details, guests: [] })
	default:
		return details.retailer ? [{ label: 'Sold by', value: details.retailer }] : []
	}
}

const detailRows = (booking: Shown, changes: UpdateChange[]): UpdateRow[] => {
	const own = changes.filter(({ path }) => !(path in HEADER_LABELS) && !/^(segments|passengers|guests)\b/.test(path))
	const between = (made: UpdateChange[]): UpdateRow[] => {
		const next = copy(booking.details)
		made.forEach((change) => withValue(next, change.path, change.after))
		for (const key of ['pickup', 'dropoff', 'checkIn', 'checkOut'] as const) {
			const [was, is]: (WhenWhere | undefined)[] = [booking.details[key], next[key]]
			if (is && is.local === was?.local) {
				is.timezone = was?.timezone
			}
		}
		return differing(detailFields(booking.type, booking.details), detailFields(booking.type, next))
	}
	return inOrder([
		...between(own.filter((change) => !change.replacedAt)),
		...own.filter((change) => change.replacedAt)
			.flatMap((change) => between([change]).map((entry) => ({ ...entry, replacedAt: change.replacedAt ?? null }))),
	])
}

/**
 * The rows of the card's table, in the order of the fields below it.
 * @param booking the booking as it is
 * @param plan what the update would do to it
 */
export const updateRows = (booking: Shown, plan: NonNullable<BookingUpdate['plan']>): UpdateRow[] => {
	const changes = [...plan.changes, ...plan.replaced]
	return [
		...headerRows(booking, changes),
		...detailRows(booking, changes),
		...peopleRows(booking, changes),
		...allLegRows(booking, changes),
	]
}

/* ----------------------------------------------------------- which, and how far */

/**
 * Which pending update the card shows: the one the user went to, as long as it is
 * there, else the one of the email they came from, else the oldest.
 * @param pending the booking's pending updates, oldest first
 * @param chosen id of the update the user went to with the arrows
 * @param messageId id of the email the booking was opened from
 * @return its place in the list, or -1 when nothing is pending
 */
export const shownUpdate = (
	pending: Pick<BookingUpdate, 'id' | 'message'>[],
	chosen: number | null,
	messageId: number | null,
): number => {
	const byId = pending.findIndex((update) => update.id === chosen)
	if (byId !== -1) {
		return byId
	}
	const byMessage = messageId === null ? -1 : pending.findIndex((update) => update.message?.id === messageId)
	return byMessage === -1 ? Math.min(0, pending.length - 1) : byMessage
}

/**
 * What an email's updates come to, as the server sums them up for a list row: one
 * still waits, else one was applied, else all were rejected.
 * @param updates the open email's updates
 */
export const updateState = (updates: Pick<BookingUpdate, 'state'>[]): UpdateState | null =>
	(['pending', 'applied', 'rejected'] as const).find((state) => updates.some((update) => update.state === state)) ?? null
