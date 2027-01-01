import type { SortColumn, SortDirection } from './grid'
import { formatSpan, localDate } from './grid'
import type {
	BookingListParams,
	BookingBase,
	CarDetails,
	HotelDetails,
	JourneyDetails,
	JourneySegment,
	ReviewState,
	WhenWhere,
} from './api'

// Common named entities plus numeric/hex refs (&#39; &#x27; …). Source emails
// occasionally ship a plain-text part that was naively tag-stripped upstream
// without decoding entities, so titles/names extracted from it can carry
// literal "&#39;" etc. through to booking titles and (via copy/paste or
// pre-filled trip names) trip names. Decode defensively wherever such text is
// displayed, so a leftover entity reads as a normal character instead of
// literal markup.
const NAMED_ENTITIES: Record<string, string> = {
	amp: '&',
	lt: '<',
	gt: '>',
	quot: '"',
	apos: '\'',
	nbsp: ' ',
	mdash: '—',
	ndash: '–',
	hellip: '…',
}

const decodeOnce = (value: string): string => {
	return value.replace(/&(#\d+|#x[0-9a-f]+|[a-z]+);/gi, (match, ref: string): string => {
		if (ref[0] === '#') {
			const codePoint = ref[1]?.toLowerCase() === 'x' ? parseInt(ref.slice(2), 16) : parseInt(ref.slice(1), 10)
			// fromCodePoint throws above U+10FFFF, and this runs inside every
			// label, so one bad reference would take down the view reading it.
			return Number.isNaN(codePoint) || codePoint > 0x10FFFF ? match : String.fromCodePoint(codePoint)
		}
		const decoded = NAMED_ENTITIES[ref.toLowerCase()]
		return decoded ?? match
	})
}

/**
 * Decode common HTML entities in plain text pulled from email content.
 * Some source emails are double-encoded (e.g. "&amp;#39;"): a single pass
 * only turns that into "&#39;", since the newly-formed entity isn't
 * re-scanned within the same replace(). Loop until stable (capped) to fully
 * resolve those.
 * @param value the raw text, possibly containing HTML entities
 */
export const decodeHtmlEntities = (value: string): string => {
	let decoded = value
	for (let i = 0; i < 3; i++) {
		const next = decodeOnce(decoded)
		if (next === decoded) {
			break
		}
		decoded = next
	}
	return decoded
}

/**
 * A single labelled field ready to render as "Label: value".
 *
 * `value` may be a list, which renders as one line per entry. Seats are why:
 * a leg has one per passenger, and folding them into a sentence puts a table
 * inside a string.
 */
export interface SegmentField {
	label: string
	value: string | string[]
}

/**
 * Format an ISO-ish local wall-clock string for display.
 * Turns "2026-08-28T17:30:00" into "2026-08-28 17:30"; a date-only midnight
 * ("2026-08-28T00:00:00") renders as just the date. Leaves anything
 * unrecognised untouched. No timezone conversion is performed (V8).
 * @param value the stored local string, or null
 */
export const formatDateTime = (value: string | null | undefined): string => {
	if (!value) {
		return ''
	}
	const match = value.match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/)
	if (!match) {
		return value
	}
	return match[2] === '00:00' ? match[1] : `${match[1]} ${match[2]}`
}

// Format a local instant + optional timezone as "2026-08-28 17:30 (Europe/Oslo)".
const formatWhen = (when: WhenWhere | undefined): string => {
	const time = formatDateTime(when?.local)
	if (!time) {
		return ''
	}
	return when?.timezone ? `${time} (${when.timezone})` : time
}

// Push a labelled field only when it carries a value.
const collect = (fields: SegmentField[], label: string, value: string | null | undefined): void => {
	if (value !== null && value !== undefined && value !== '') {
		fields.push({ label, value })
	}
}

// Push a labelled field only when the list has something in it.
const collectAll = (fields: SegmentField[], label: string, values: string[]): void => {
	if (values.length > 0) {
		fields.push({ label, value: values })
	}
}

/**
 * "Coach 8, seat 18", named by who sits there when the ticket says.
 *
 * Falls back to the leg's own `coach`/`seat` when no assignment list was
 * extracted — rows created before seats were per passenger still read correctly.
 * @param seg the leg whose seating to describe
 */
export const seatLines = (seg: JourneySegment): string[] => {
	const assignments = seg.seats ?? []
	const seats = assignments.length > 0
		? assignments
		: [{ passenger: null, coach: seg.coach, seat: seg.seat }]
	return seats
		.map((s) => {
			const where = [
				s.coach ? `coach ${s.coach}` : null,
				s.seat ? `seat ${s.seat}` : null,
			].filter(Boolean).join(', ')
			if (!where) {
				return ''
			}
			// Sentence case only at the start of the line, so an unattributed seat
			// reads "Coach 8, seat 18" and an attributed one keeps the name first.
			return s.passenger ? `${s.passenger}: ${where}` : where.charAt(0).toUpperCase() + where.slice(1)
		})
		.filter((line) => line !== '')
}

/**
 * The booking's travel span for the grid's Travel dates column.
 * @param booking the booking to describe
 */
export const bookingSpan = (booking: BookingBase): string =>
	formatSpan(booking.startDate, booking.endDate)

/**
 * Labelled fields for one flight leg. Only populated fields are returned so a
 * sparse leg doesn't render empty rows.
 * @param seg the flight segment
 */
export const flightSegmentFields = (seg: JourneySegment): SegmentField[] => {
	const fields: SegmentField[] = []
	const flight = [seg.carrier, seg.flightNumber].filter(Boolean).join(' ')
	collect(fields, 'Flight', flight || null)
	collect(fields, 'Operated by', seg.operatingCarrier)
	collect(fields, 'Origin', seg.origin)
	collect(fields, 'Destination', seg.destination)
	collect(fields, 'Departure', formatWhen({ local: seg.departureLocal, timezone: seg.departureTimezone }))
	collect(fields, 'Arrival', formatWhen({ local: seg.arrivalLocal, timezone: seg.arrivalTimezone }))
	collect(fields, 'Cabin', seg.cabinClass)
	if (seg.seats?.length) {
		collectAll(fields, 'Seats', seatLines(seg))
	} else {
		collect(fields, 'Seat', seg.seat)
	}
	collect(fields, 'Terminal', seg.terminal)
	collect(fields, 'Gate', seg.gate)
	return fields
}

/**
 * Labelled fields describing a car rental (supplier, car, pickup/dropoff, driver).
 * @param details the car-rental details
 */
export const carFields = (details: CarDetails): SegmentField[] => {
	const fields: SegmentField[] = []
	collect(fields, 'Supplier', details.supplier)
	collect(fields, 'Rental company', details.rentalCompany)
	collect(fields, 'Car type', details.carType)
	collect(fields, 'Features', (details.carFeatures ?? []).join(', ') || null)
	collect(fields, 'Driver', details.driver?.name)
	collect(fields, 'Pick-up', details.pickup?.location)
	collect(fields, 'Pick-up time', formatWhen(details.pickup))
	collect(fields, 'Drop-off', details.dropoff?.location)
	collect(fields, 'Drop-off time', formatWhen(details.dropoff))
	return fields
}

/**
 * Labelled fields describing an accommodation stay.
 * @param details the accommodation details
 */
export const hotelFields = (details: HotelDetails): SegmentField[] => {
	const fields: SegmentField[] = []
	collect(fields, 'Property', details.propertyName)
	collect(fields, 'Address', details.address)
	collect(fields, 'Check-in', formatWhen(details.checkIn))
	collect(fields, 'Check-out', formatWhen(details.checkOut))
	collect(fields, 'Room', details.roomType)
	collect(fields, 'Board', details.board)
	collect(fields, 'Rooms', details.numberOfRooms != null ? String(details.numberOfRooms) : null)
	const guests = (details.guests ?? []).map((g) => g.name).filter(Boolean).join(', ')
	collect(fields, 'Guests', guests || null)
	return fields
}

/**
 * Labelled fields for one train or coach leg.
 *
 * Same shape as `flightSegmentFields` and deliberately not the same function:
 * the fields a ticket actually names differ (a coach and a platform, not a
 * terminal and a gate), and folding both into one would mean rendering a "Gate"
 * row for a train and a "Class" row that means two different things.
 * @param seg the journey segment
 */
export const journeySegmentFields = (seg: JourneySegment): SegmentField[] => {
	const fields: SegmentField[] = []
	const service = [seg.carrier, seg.serviceNumber].filter(Boolean).join(' ')
	collect(fields, 'Service', service || null)
	collect(fields, 'Origin', seg.origin)
	collect(fields, 'Destination', seg.destination)
	collect(fields, 'Departure', formatWhen({ local: seg.departureLocal, timezone: seg.departureTimezone }))
	collect(fields, 'Arrival', formatWhen({ local: seg.arrivalLocal, timezone: seg.arrivalTimezone }))
	collect(fields, 'Class', seg.fareClass)
	collectAll(fields, 'Seats', seatLines(seg))
	collect(fields, 'Platform', seg.platform)
	return fields
}

/**
 * Passenger summary lines for a journey (name + whatever the ticket adds).
 *
 * Frequent-flyer numbers only ever appear on flights and ticket numbers mostly
 * on rail and coach tickets, but the line is built the same way for both: only
 * populated extras are shown, so a bus passenger simply has no FF suffix.
 * @param details the flight, train or bus details
 */
export const passengerLines = (details: JourneyDetails): string[] =>
	(details.passengers ?? [])
		.map((p) => {
			const extras = [
				p.frequentFlyer ? `FF ${p.frequentFlyer}` : null,
				p.ticketNumber ? `ticket ${p.ticketNumber}` : null,
				// Off-schema, but shown rather than silently dropped — see Passenger.seat.
				p.seat ? `seat ${p.seat}` : null,
				p.baggage ? `bag ${p.baggage}` : null,
			].filter(Boolean).join(', ')
			const name = p.name ?? ''
			return extras ? `${name} (${extras})` : name
		})
		.filter((line) => line.trim() !== '')

/**
 * What to ask `GET /api/bookings` for, with the viewer's date in it. Without
 * `today` the server does not refuse a travel sort, it quietly falls back to
 * newest first, so every list of bookings goes through here.
 * @param params the filters and the order
 */
export const bookingListParams = (params: Omit<BookingListParams, 'today'>): BookingListParams =>
	({ ...params, today: localDate() })

/**
 * Whether the review filter lets a booking through, by the rule the server
 * lists by. For the one record that is open; the list itself comes filtered.
 * @param filter the chip's key
 * @param booking the open booking
 * @param hasPossibleDuplicate whether it is live and has another live booking to settle
 * @param hasPendingUpdate whether it is live and has an update to decide on
 */
export const passesReviewFilter = (
	filter: string,
	booking: Pick<BookingBase, 'reviewState'>,
	hasPossibleDuplicate: boolean,
	hasPendingUpdate: boolean,
): boolean => {
	switch (filter) {
	case 'all':
		return true
	case 'review':
		return booking.reviewState === 'draft' || hasPossibleDuplicate || hasPendingUpdate
	case 'settled':
		return booking.reviewState === 'confirmed' && !hasPossibleDuplicate && !hasPendingUpdate
	case 'put_away':
		return booking.reviewState === 'archived' || booking.reviewState === 'discarded'
	default:
		return false
	}
}

/** The Bookings grid's sortable columns — one per column heading. */
export type BookingSort = 'title' | 'trip' | 'type' | 'provider' | 'reference' | 'travel' | 'added' | 'reviewState'

/**
 * The Bookings grid's sort modes: the shared asc/desc, plus 'smart', the
 * travel-from-today order only the Travel dates column offers: what is under way
 * or coming up first, then the past, most recent first, undated last. The server
 * does the ordering (BookingMapper::applyOrder).
 */
export type BookingSortDirection = SortDirection | 'smart'

/**
 * The Bookings grid's columns, in display order. Same contract as
 * MESSAGE_COLUMNS: labels live in the component so `t()` sees literal strings
 * and this module stays free of @nextcloud/* imports (§7 of CLAUDE.md).
 *
 * 'travel' is the default, and the only column with an ordering specific to
 * travel rather than to text or time. It opens on 'smart'
 * and its heading cycles smart → plain descending → plain ascending → smart.
 */
export const BOOKING_COLUMNS: SortColumn<BookingSort, BookingSortDirection>[] = [
	{ key: 'title', defaultDirection: 'asc' },
	{ key: 'trip', defaultDirection: 'asc' },
	{ key: 'type', defaultDirection: 'asc' },
	{ key: 'provider', defaultDirection: 'asc' },
	{ key: 'reference', defaultDirection: 'asc' },
	{ key: 'travel', defaultDirection: 'smart', cycle: ['smart', 'desc', 'asc'] },
	{ key: 'added', defaultDirection: 'desc' },
	{ key: 'reviewState', defaultDirection: 'asc' },
]

/**
 * Where "Restore" puts a booking, decided by what it is being restored *from*
 * rather than by where it had been before.
 *
 * - **Discarded → draft, always**, even if it was confirmed when you discarded
 *   it. Discarding is how you say "this is wrong"; taking that back means the
 *   booking is worth another look, not that it is right. Draft is the state that
 *   means "needs review", so that is where the second look starts — and
 *   confirming from there is one click, with the trip picker attached.
 * - **Archived → confirmed.** Archiving is not rejection, it is completion: the
 *   travel happened and you are done with it. Un-archiving should not demand
 *   that you vouch for the booking a second time. Archive is only reachable from
 *   confirmed (see reviewActions), so there is no other state to return to.
 *
 * This is also what keeps trip links coherent: an archived booking keeps its
 * trip, and restoring puts it back in the one state where being linked is legal.
 * A discarded booking has already been unlinked server-side, so it comes back a
 * plain unfiled draft.
 *
 * Branches on `reviewState`, not on `confirmedAt` as it once did — that
 * timestamp is still recorded on a first confirmation, but nothing reads it now.
 * @param item the booking being restored
 */
export const restoreTarget = (item: BookingBase): ReviewState =>
	item.reviewState === 'archived' ? 'confirmed' : 'draft'

/**
 * The review states a booking can be moved to from where it is now, in the
 * order they should be offered. Drives the per-card action buttons.
 * @param item the booking to offer actions for
 */
export const reviewActions = (item: BookingBase): ReviewState[] => {
	switch (item.reviewState) {
	case 'draft':
		return ['confirmed', 'discarded']
	case 'confirmed':
		return ['archived', 'discarded']
	// Discarded and archived are undo-able; the only way out is back.
	default:
		return [restoreTarget(item)]
	}
}
