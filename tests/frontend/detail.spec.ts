import { describe, expect, it } from 'vitest'
import {
	DEFAULT_ROUTE,
	detailLabel,
	detailRoute,
	formatRoute,
	keepsView,
	matchRoute,
	parseRoute,
} from '../../src/detail'

describe('parseRoute', () => {
	it('reads a view and an optional entity', () => {
		expect(parseRoute('#/bookings')).toEqual({ view: 'bookings', detail: null })
		expect(parseRoute('#/bookings/42')).toEqual({ view: 'bookings', detail: { type: 'booking', id: 42 } })
		expect(parseRoute('#/trips/7')).toEqual({ view: 'trips', detail: { type: 'trip', id: 7 } })
		expect(parseRoute('#/messages/19')).toEqual({ view: 'messages', detail: { type: 'message', id: 19 } })
	})

	it('tolerates the hash being written with or without slashes', () => {
		expect(parseRoute('bookings/42')).toEqual(parseRoute('#/bookings/42'))
		expect(parseRoute('#bookings/42')).toEqual(parseRoute('#/bookings/42'))
	})

	it('falls back to the default rather than a blank screen', () => {
		// A stale or hand-edited URL should still land somewhere usable.
		expect(parseRoute('')).toEqual(DEFAULT_ROUTE)
		expect(parseRoute('#/nonsense/1')).toEqual(DEFAULT_ROUTE)
	})

	it('starts on the calendar, which is the overview the rest hang off', () => {
		expect(DEFAULT_ROUTE).toEqual({ view: 'calendar', detail: null })
	})

	it('reads an entity shown over a view that is not its own', () => {
		// The three-segment form is how the calendar keeps its month on screen
		// while the panel is open.
		expect(parseRoute('#/calendar/bookings/42'))
			.toEqual({ view: 'calendar', detail: { type: 'booking', id: 42 } })
		expect(parseRoute('#/calendar/trips/7'))
			.toEqual({ view: 'calendar', detail: { type: 'trip', id: 7 } })
	})

	it('gives the calendar no rows of its own to address', () => {
		// '#/calendar/42' is not a broken booking id — the calendar simply has no
		// entity type, so the two-segment shorthand means nothing there.
		expect(parseRoute('#/calendar/42')).toEqual({ view: 'calendar', detail: null })
		expect(parseRoute('#/calendar')).toEqual({ view: 'calendar', detail: null })
	})

	it('keeps the view when the trailing entity is unusable', () => {
		expect(parseRoute('#/calendar/bookings/abc')).toEqual({ view: 'calendar', detail: null })
		expect(parseRoute('#/calendar/nonsense/42')).toEqual({ view: 'calendar', detail: null })
	})
})

describe('matchRoute', () => {
	it('reports a hash that is none of ours as null, not as the default', () => {
		// Nextcloud's own nav items are <a href="#">, so a bare '#' lands in the
		// history on every navigation click. Treating it as "go to Bookings" is
		// what broke moving between views: the click switched, the stray hash
		// switched straight back.
		expect(matchRoute('#')).toBeNull()
		expect(matchRoute('')).toBeNull()
		expect(matchRoute('#/nonsense')).toBeNull()
	})

	it('still resolves real routes', () => {
		expect(matchRoute('#/trips/7')).toEqual({ view: 'trips', detail: { type: 'trip', id: 7 } })
	})

	it('ignores an id that is not a positive integer', () => {
		// Number('') is 0 and Number('abc') is NaN — neither is a real id.
		expect(parseRoute('#/bookings/abc').detail).toBeNull()
		expect(parseRoute('#/bookings/0').detail).toBeNull()
		expect(parseRoute('#/bookings/-3').detail).toBeNull()
	})
})

describe('formatRoute', () => {
	it('round-trips through parseRoute', () => {
		const hashes = [
			'#/bookings', '#/bookings/42', '#/trips/7', '#/messages/19',
			'#/calendar', '#/calendar/bookings/42', '#/calendar/trips/7',
		]
		for (const hash of hashes) {
			expect(formatRoute(parseRoute(hash))).toBe(hash)
		}
	})

	it('collapses to the shorthand when the entity is shown over its own list', () => {
		// So the URLs people already have keep being the ones we generate.
		expect(formatRoute({ view: 'bookings', detail: { type: 'booking', id: 42 } }))
			.toBe('#/bookings/42')
	})
})

describe('detailRoute', () => {
	it('switches the list underneath to the entity it belongs to', () => {
		// Opening a booking from a message also moves the view, so closing the
		// panel leaves you somewhere coherent rather than on an unrelated list.
		expect(detailRoute('booking', 42)).toEqual({ view: 'bookings', detail: { type: 'booking', id: 42 } })
		expect(detailRoute('trip', 7).view).toBe('trips')
	})

	it('stays put when asked to, so the calendar is not taken off screen', () => {
		expect(detailRoute('booking', 42, 'calendar'))
			.toEqual({ view: 'calendar', detail: { type: 'booking', id: 42 } })
	})

	it('marks only the calendar as a view that holds its ground', () => {
		// The lists are each about one kind of thing, so opening a different kind
		// there genuinely means you have left; the calendar is what you work from.
		expect(keepsView('calendar', 'booking')).toBe(true)
		expect(keepsView('calendar', 'trip')).toBe(true)
		expect(keepsView('bookings', 'booking')).toBe(false)
		expect(keepsView('trips', 'trip')).toBe(false)
		expect(keepsView('messages', 'message')).toBe(false)
	})

	it('hands over to the list for a message, even from the calendar', () => {
		// A message is an email, not something that happens on a day: holding the
		// month behind it would show a grid with no bearing on the panel. The list
		// can also expand the row, which is where the raw model response lives.
		expect(keepsView('calendar', 'message')).toBe(false)
		expect(detailRoute('message', 19, null).view).toBe('messages')
	})
})

describe('detailLabel', () => {
	it('names each kind of thing, falling back when the title is empty', () => {
		expect(detailLabel({ type: 'booking', item: { title: 'AMS → SOU', type: 'flight' } })).toBe('AMS → SOU')
		expect(detailLabel({ type: 'booking', item: { title: null, type: 'flight' } })).toBe('flight')
		expect(detailLabel({ type: 'message', item: { subject: null, messageId: '<abc@example.com>' } })).toBe('<abc@example.com>')
	})

	it('decodes a leftover entity, as the panel itself shows the title', () => {
		expect(detailLabel({ type: 'booking', item: { title: 'Sebie&#39;s birthday', type: 'flight' } })).toBe('Sebie\'s birthday')
	})
})
