import { describe, expect, it } from 'vitest'
import type { Booking, Trip, TripSummary } from '../../src/api'
import {
	TRIP_TYPES,
	canCreateTrip,
	filterTripsByPeriod,
	searchTrips,
	sortTrips,
	isTripType,
	suggestedTrips,
	tripPeriod,
	tripRows as rowsFromSummaries,
} from '../../src/trips'

const now = new Date('2026-08-14T12:00:00Z')

const trip = (overrides: Partial<Trip> = {}): Trip => ({
	id: 1,
	name: 'Summer',
	type: null,
	color: null,
	startDate: null,
	endDate: null,
	notes: null,
	...overrides,
})

const booking = (overrides: Partial<Booking> = {}): Booking => ({
	id: 1,
	tripId: 1,
	type: 'flight',
	provider: 'KLM',
	bookingReference: 'YGUE6T',
	confirmationNumber: null,
	title: 'AMS → SOU',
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

// What the server adds to a trip, so the cases below can be written as bookings.
// How it really does that is BookingMapper::findTripFacts' test.
const summary = (item: Trip, linked: Booking[]): TripSummary => {
	const days = linked.flatMap((b) => [b.startDate, b.endDate ?? b.startDate])
		.filter((day): day is string => day !== null)
		.map((day) => day.slice(0, 10))
		.sort()
	return {
		...item,
		spanStart: days[0] ?? null,
		spanEnd: days.at(-1) ?? null,
		bookingTypes: [...new Set(linked.map((b) => b.type))].sort(),
		bookingCount: linked.length,
	}
}

const tripRows = (trips: Trip[], bookings: Booking[], at: Date = now): ReturnType<typeof rowsFromSummaries> =>
	rowsFromSummaries(trips.map((item) => summary(item, bookings.filter((b) => b.tripId === item.id))), at)

describe('tripPeriod', () => {
	it('places a trip either side of, or across, today', () => {
		expect(tripPeriod('2026-06-01T00:00:00', '2026-06-10T00:00:00', now)).toBe('past')
		expect(tripPeriod('2026-09-01T00:00:00', '2026-09-10T00:00:00', now)).toBe('future')
		// Started but not finished — the case the "Current" filter exists for.
		expect(tripPeriod('2026-08-01T00:00:00', '2026-08-20T00:00:00', now)).toBe('current')
	})

	it('calls a trip that starts later today current, not future', () => {
		// The regression: comparing full timestamps put a 15:20 departure under
		// "Future" until 15:20 had passed. It is today; it is current.
		const morning = new Date('2026-08-28T09:55:00')
		expect(tripPeriod('2026-08-28T15:20:00', '2026-08-30T18:00:00', morning)).toBe('current')
		// ...and still current once the day is over but the trip is not.
		expect(tripPeriod('2026-08-28T06:00:00', '2026-08-30T18:00:00', morning)).toBe('current')
	})

	it('keeps a trip that ends today out of the past', () => {
		const evening = new Date('2026-08-30T23:00:00')
		expect(tripPeriod('2026-08-28T15:20:00', '2026-08-30T18:00:00', evening)).toBe('current')
	})

	it('treats an undated trip as its own case, not as future', () => {
		expect(tripPeriod(null, null, now)).toBe('undated')
	})

	it('uses the start when there is no end', () => {
		expect(tripPeriod('2026-06-01T00:00:00', null, now)).toBe('past')
	})
})

describe('tripRows', () => {
	it('takes the dates of the bookings, not the stored ones, which go stale', () => {
		const [row] = rowsFromSummaries([{
			...trip({ startDate: '2030-01-01T00:00:00', endDate: '2030-01-09T00:00:00' }),
			spanStart: '2026-06-01',
			spanEnd: '2026-06-03',
			bookingTypes: ['accommodation', 'flight'],
			bookingCount: 4,
		}], now)
		expect(row).toMatchObject({
			start: '2026-06-01',
			end: '2026-06-03',
			types: ['accommodation', 'flight'],
			bookingCount: 4,
			period: 'past',
		})
	})

	it('gives an empty trip no period to be in', () => {
		expect(tripRows([trip()], [])[0]).toMatchObject({ start: null, types: [], bookingCount: 0, period: 'undated' })
	})
})

describe('filterTripsByPeriod', () => {
	const rows = tripRows(
		[trip({ id: 1 }), trip({ id: 2 }), trip({ id: 3 })],
		[
			booking({ id: 1, tripId: 1, startDate: '2026-09-01T08:00:00' }),
			booking({ id: 2, tripId: 2, startDate: '2026-06-01T08:00:00' }),
		],
		now,
	)

	it('keeps one period at a time', () => {
		expect(filterTripsByPeriod(rows, 'future').map((r) => r.trip.id)).toEqual([1])
		expect(filterTripsByPeriod(rows, 'past').map((r) => r.trip.id)).toEqual([2])
	})

	it('shows undated trips under "all" only — otherwise they are unreachable', () => {
		expect(filterTripsByPeriod(rows, 'all')).toHaveLength(3)
		expect(filterTripsByPeriod(rows, 'current')).toEqual([])
		expect(filterTripsByPeriod(rows, 'future').map((r) => r.trip.id)).not.toContain(3)
	})
})

describe('sortTrips', () => {
	const rows = tripRows(
		[trip({ id: 1, name: 'zermatt' }), trip({ id: 2, name: 'Alps' }), trip({ id: 3, name: 'Undated' })],
		[
			booking({ id: 1, tripId: 1, startDate: '2026-09-01T08:00:00' }),
			booking({ id: 2, tripId: 2, startDate: '2026-06-01T08:00:00' }),
			booking({ id: 3, tripId: 2, startDate: '2026-06-02T08:00:00' }),
		],
		now,
	)

	it('sorts by name case-insensitively', () => {
		expect(sortTrips(rows, 'name', 'asc').map((r) => r.trip.id)).toEqual([2, 3, 1])
	})

	it('sorts plainly by start when asked asc or desc, undated last in both', () => {
		expect(sortTrips(rows, 'travel', 'asc').map((r) => r.trip.id)).toEqual([2, 1, 3])
		expect(sortTrips(rows, 'travel', 'desc').map((r) => r.trip.id)).toEqual([1, 2, 3])
	})

	describe('from today (the default)', () => {
		// Today is 14 Aug. Current and coming trips soonest first, then the past
		// most recent first, then undated by name — as the Bookings grid does.
		const smart = tripRows(
			[
				trip({ id: 1, name: 'Spring' }),
				trip({ id: 2, name: 'Christmas' }),
				trip({ id: 3, name: 'Under way' }),
				trip({ id: 4, name: 'Summer' }),
				trip({ id: 5, name: 'Zanzibar' }),
				trip({ id: 6, name: 'Autumn' }),
				trip({ id: 7, name: 'Atlas' }),
			],
			[
				booking({ id: 1, tripId: 1, startDate: '2026-04-01T08:00:00' }),
				booking({ id: 2, tripId: 2, startDate: '2026-12-22T08:00:00' }),
				// Began before today, ends after it: current, so first.
				booking({ id: 3, tripId: 3, startDate: '2026-08-10T08:00:00', endDate: '2026-08-20T08:00:00' }),
				booking({ id: 4, tripId: 4, startDate: '2026-07-01T08:00:00' }),
				booking({ id: 5, tripId: 6, startDate: '2026-10-01T08:00:00' }),
			],
			now,
		)

		it('puts what is under way or coming first, then the past, undated last', () => {
			expect(sortTrips(smart, 'travel', 'smart').map((r) => r.trip.id)).toEqual([3, 6, 2, 4, 1, 7, 5])
		})

		it('is what sortTrips does when no direction is given', () => {
			expect(sortTrips(smart, 'travel').map((r) => r.trip.id)).toEqual([3, 6, 2, 4, 1, 7, 5])
		})
	})

	it('sorts by booking count numerically', () => {
		expect(sortTrips(rows, 'bookings', 'desc').map((r) => r.trip.id)).toEqual([2, 1, 3])
	})

	it('does not mutate the input', () => {
		const copy = [...rows]
		sortTrips(rows, 'name', 'asc')
		expect(rows).toEqual(copy)
	})
})

describe('suggestedTrips', () => {
	// Norway runs 14–28 Aug; Christmas is months away; Canary has no dates.
	const rows = tripRows(
		[trip({ id: 1, name: 'Norway' }), trip({ id: 2, name: 'Christmas' }), trip({ id: 3, name: 'Canary' })],
		[
			booking({ id: 1, tripId: 1, startDate: '2026-08-14T08:00:00', endDate: '2026-08-28T20:00:00' }),
			booking({ id: 2, tripId: 2, startDate: '2026-12-22T08:00:00', endDate: '2026-12-28T20:00:00' }),
			booking({ id: 3, tripId: 3, startDate: null }),
		],
		now,
	)

	it('suggests the trip whose dates the booking falls inside', () => {
		const candidate = booking({ tripId: null, startDate: '2026-08-20T09:00:00', endDate: '2026-08-22T09:00:00' })
		expect(suggestedTrips(rows, candidate).map((r) => r.trip.id)).toEqual([1])
	})

	it('allows two days of slack — a flight home lands after checkout', () => {
		const dayAfter = booking({ tripId: null, startDate: '2026-08-30T06:00:00', endDate: null })
		expect(suggestedTrips(rows, dayAfter).map((r) => r.trip.id)).toEqual([1])
		// ...but not indefinitely.
		const weekAfter = booking({ tripId: null, startDate: '2026-09-04T06:00:00', endDate: null })
		expect(suggestedTrips(rows, weekAfter)).toEqual([])
	})

	it('suggests nothing for a booking with no dates, so the section disappears', () => {
		expect(suggestedTrips(rows, booking({ startDate: null }))).toEqual([])
	})

	it('never suggests a trip with no dated bookings — there is nothing to compare', () => {
		const candidate = booking({ startDate: '2026-08-20T09:00:00' })
		expect(suggestedTrips(rows, candidate).map((r) => r.trip.id)).not.toContain(3)
	})

	it('orders by nearest start when several overlap', () => {
		const overlapping = tripRows(
			[trip({ id: 1, name: 'Far' }), trip({ id: 2, name: 'Near' })],
			[
				booking({ id: 1, tripId: 1, startDate: '2026-08-01T08:00:00', endDate: '2026-08-30T20:00:00' }),
				booking({ id: 2, tripId: 2, startDate: '2026-08-19T08:00:00', endDate: '2026-08-25T20:00:00' }),
			],
			now,
		)
		const candidate = booking({ startDate: '2026-08-20T09:00:00', endDate: '2026-08-21T09:00:00' })
		expect(suggestedTrips(overlapping, candidate).map((r) => r.trip.id)).toEqual([2, 1])
	})
})

describe('searchTrips', () => {
	const rows = tripRows(
		[trip({ id: 1, name: 'Norway' }), trip({ id: 2, name: 'Christmas in Oslo' }), trip({ id: 3, name: 'Canary' })],
		[
			booking({ id: 1, tripId: 1, startDate: '2026-08-14T08:00:00' }),
			booking({ id: 2, tripId: 2, startDate: '2026-12-22T08:00:00' }),
		],
		now,
	)

	it('matches case-insensitively on any part of the name', () => {
		expect(searchTrips(rows, 'osl').map((r) => r.trip.id)).toEqual([2])
	})

	it('returns everything for an empty query, most recent travel first, undated last', () => {
		expect(searchTrips(rows, '').map((r) => r.trip.id)).toEqual([2, 1, 3])
	})
})

describe('canCreateTrip', () => {
	const rows = tripRows([trip({ id: 1, name: 'Norway' })], [], now)

	it('offers to create a name that does not exist yet', () => {
		expect(canCreateTrip(rows, 'Ski trip')).toBe(true)
	})

	it('does not offer a duplicate, whatever the casing or padding', () => {
		expect(canCreateTrip(rows, '  norway ')).toBe(false)
	})

	it('offers nothing for an empty search', () => {
		expect(canCreateTrip(rows, '   ')).toBe(false)
	})
})

describe('trip types', () => {
	it('offers work before leisure — the one people file deliberately', () => {
		expect(TRIP_TYPES).toEqual(['work', 'leisure'])
	})

	it('recognises the types it offers', () => {
		for (const type of TRIP_TYPES) {
			expect(isTripType(type)).toBe(true)
		}
	})

	it('rejects a slug it does not know, so the UI never renders a raw value', () => {
		// A row written by a newer version, or by hand.
		expect(isTripType('sabbatical')).toBe(false)
		expect(isTripType('')).toBe(false)
		expect(isTripType('Work')).toBe(false)
	})

	it('treats an unclassified trip as having no type', () => {
		expect(isTripType(null)).toBe(false)
	})
})

describe('sortTrips by type', () => {
	const rows = (): ReturnType<typeof tripRows> => tripRows([
		trip({ id: 1, name: 'Alps', type: 'work' }),
		trip({ id: 2, name: 'Canary', type: 'leisure' }),
		trip({ id: 3, name: 'Unclassified', type: null }),
	], [])

	it('orders by type, ascending', () => {
		expect(sortTrips(rows(), 'type', 'asc').map((r) => r.trip.id)).toEqual([2, 1, 3])
	})

	it('sinks unclassified trips in both directions, not just one', () => {
		// A trip with no type is unsortable on this column, not "smallest".
		expect(sortTrips(rows(), 'type', 'asc').at(-1)?.trip.id).toBe(3)
		expect(sortTrips(rows(), 'type', 'desc').at(-1)?.trip.id).toBe(3)
	})

	it('sorts on the stored slug, keeping the module free of translations', () => {
		expect(sortTrips(rows(), 'type', 'desc').map((r) => r.trip.type)).toEqual(['work', 'leisure', null])
	})
})
