import { ref, shallowRef } from 'vue'
import type { Ref } from 'vue'
import type { CalendarBooking, Page } from './api'
import { latestOnly } from './latest'

/** The days on the grid, both inclusive, and whether put-away bookings show. */
export interface CalendarRange {
	from: string
	to: string
	showAll: boolean
}

export interface CalendarRangeLoader {
	bookings: Ref<CalendarBooking[]>
	/** The range holds more bookings than one request returns. */
	truncated: Ref<boolean>
	/** Show a range, from memory when it was loaded since the last clear. */
	load: (range: CalendarRange) => Promise<void>
	/** Forget every loaded range. What is on screen stays until the next load. */
	clear: () => void
}

/**
 * The range a month view needs: every day drawn, the neighbouring months'
 * days included.
 * @param weeks the grid's weeks, from monthWeeks
 * @param showAll whether discarded and archived bookings show
 */
export const visibleRange = (weeks: string[][], showAll: boolean): CalendarRange => {
	const days = weeks.flat()
	return { from: days[0]!, to: days[days.length - 1]!, showAll }
}

/**
 * Loads the calendar's bookings by range, so paging back and forth between
 * months does not fetch them again.
 * @param fetchRange reads one range
 */
export const createCalendarRange = (
	fetchRange: (range: CalendarRange) => Promise<Page<CalendarBooking>>,
): CalendarRangeLoader => {
	const bookings = shallowRef<CalendarBooking[]>([])
	const truncated = ref(false)
	const turn = latestOnly()
	let cache = new Map<string, Page<CalendarBooking>>()

	const show = (page: Page<CalendarBooking>): void => {
		bookings.value = page.items
		truncated.value = page.total > page.items.length
	}

	return {
		bookings,
		truncated,
		load: async (range) => {
			// Taken even for a hit: a slower request for another month must not
			// land on top of this one.
			const isLatest = turn()
			const key = `${range.from}|${range.to}|${range.showAll}`
			const known = cache.get(key)
			if (known !== undefined) {
				show(known)
				return
			}
			// The cache as it is now: an answer that was asked for before a clear
			// is old news and must not fill the new one.
			const target = cache
			try {
				const page = await fetchRange(range)
				target.set(key, page)
				if (isLatest()) {
					show(page)
				}
			} catch (e) {
				if (isLatest()) {
					throw e
				}
			}
		},
		clear: () => {
			cache = new Map()
		},
	}
}
