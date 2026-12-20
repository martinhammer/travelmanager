import { describe, expect, it, vi } from 'vitest'
import type { CalendarBooking, Page } from '../../src/api'
import { monthWeeks } from '../../src/calendar'
import type { CalendarRange } from '../../src/calendarRange'
import { createCalendarRange, visibleRange } from '../../src/calendarRange'

const page = (ids: number[], total = ids.length): Page<CalendarBooking> =>
	({ items: ids.map((id) => ({ id }) as CalendarBooking), total, offset: 0, limit: 500 })

const range = (month: string, showAll = false): CalendarRange =>
	({ from: `2026-${month}-01`, to: `2026-${month}-28`, showAll })

const manual = () => {
	const requests: { range: CalendarRange, resolve: (p: Page<CalendarBooking>) => void, reject: (e: Error) => void }[] = []
	const loader = createCalendarRange((asked) => new Promise((resolve, reject) => {
		requests.push({ range: asked, resolve, reject })
	}))
	const shown = (): number[] => loader.bookings.value.map((b) => b.id)
	return { loader, requests, shown }
}

describe('visibleRange', () => {
	it('covers every day drawn, the neighbouring months’ included', () => {
		// September 2026 starts on a Tuesday and ends on a Wednesday.
		expect(visibleRange(monthWeeks({ year: 2026, month: 9 }, 1), true))
			.toEqual({ from: '2026-08-31', to: '2026-10-04', showAll: true })
	})
})

describe('createCalendarRange', () => {
	it('fetches each range once, until it is told to forget', async () => {
		const fetch = vi.fn(async (asked: CalendarRange) => page(asked.showAll ? [1, 2] : [1]))
		const loader = createCalendarRange(fetch)
		await loader.load(range('08'))
		await loader.load(range('09'))
		await loader.load(range('08'))
		expect(fetch).toHaveBeenCalledTimes(2)
		// Put-away bookings are another question about the same days.
		await loader.load(range('08', true))
		expect(fetch).toHaveBeenCalledTimes(3)
		expect(loader.bookings.value).toHaveLength(2)
		loader.clear()
		expect(loader.bookings.value).toHaveLength(2)
		await loader.load(range('08'))
		expect(fetch).toHaveBeenCalledTimes(4)
	})

	it('does not draw a month that has been paged past', async () => {
		const { loader, requests, shown } = manual()
		const slow = loader.load(range('08'))
		const fast = loader.load(range('09'))
		requests[1]!.resolve(page([9]))
		await fast
		requests[0]!.resolve(page([8]))
		await slow
		expect(shown()).toEqual([9])
		// It was still worth keeping.
		await loader.load(range('08'))
		expect(requests).toHaveLength(2)
		expect(shown()).toEqual([8])
	})

	it('does not let a remembered month be overwritten by a slower one', async () => {
		const { loader, requests, shown } = manual()
		const first = loader.load(range('08'))
		requests[0]!.resolve(page([8]))
		await first
		const slow = loader.load(range('09'))
		await loader.load(range('08'))
		requests[1]!.resolve(page([9]))
		await slow
		expect(shown()).toEqual([8])
	})

	it('does not remember an answer that was asked for before a clear', async () => {
		const { loader, requests } = manual()
		const stale = loader.load(range('08'))
		loader.clear()
		requests[0]!.resolve(page([8]))
		await stale
		loader.load(range('08'))
		expect(requests).toHaveLength(2)
	})

	it('says when a range holds more than it was given', async () => {
		const { loader, requests } = manual()
		const load = loader.load(range('08'))
		requests[0]!.resolve(page([1, 2], 3))
		await load
		expect(loader.truncated.value).toBe(true)
	})

	it('keeps what it shows when a load fails, and tries again next time', async () => {
		const { loader, requests, shown } = manual()
		const first = loader.load(range('08'))
		requests[0]!.resolve(page([8]))
		await first
		const failing = loader.load(range('09'))
		requests[1]!.reject(new Error('offline'))
		await expect(failing).rejects.toThrow('offline')
		expect(shown()).toEqual([8])
		loader.load(range('09'))
		expect(requests).toHaveLength(3)
	})
})
