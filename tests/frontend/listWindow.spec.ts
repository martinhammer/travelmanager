import { describe, expect, it, vi } from 'vitest'
import type { Page } from '../../src/api'
import type { PageRange } from '../../src/listWindow'
import { PAGE_SIZE, createListWindow } from '../../src/listWindow'

interface Row { id: number }

const rows = (from: number, count: number): Row[] => Array.from({ length: count }, (_, i) => ({ id: from + i }))

/** A list whose requests are answered by hand, in whatever order a test needs. */
const manual = () => {
	const requests: {
		params: string
		range: PageRange
		answer: (items: Row[], total: number) => void
		fail: () => void
	}[] = []
	const list = createListWindow<Row, string>((params, range) => new Promise<Page<Row>>((resolve, reject) => {
		requests.push({
			params,
			range,
			answer: (items, total) => resolve({ items, total, ...range }),
			fail: () => reject(new Error('offline')),
		})
	}))
	return { list, requests }
}

/** A list over a server that holds `stored`. */
const backed = (stored: Row[]) => {
	const fetch = vi.fn(async (params: string, { offset, limit }: PageRange) =>
		({ items: stored.slice(offset, offset + limit), total: stored.length, offset, limit }))
	return { list: createListWindow<Row, string>(fetch), fetch }
}

const ids = (items: Row[]): number[] => items.map((row) => row.id)

describe('createListWindow', () => {
	it('loads page after page until there is no more', async () => {
		const { list, fetch } = backed(rows(1, 250))
		await list.loadFirst('all')
		expect([list.items.value.length, list.total.value, list.hasMore.value]).toEqual([100, 250, true])
		await list.loadMore()
		await list.loadMore()
		expect(ids(list.items.value)).toEqual(ids(rows(1, 250)))
		expect(list.hasMore.value).toBe(false)
		await list.loadMore()
		expect(fetch).toHaveBeenCalledTimes(3)
	})

	it('drops a row it already has when the server’s list shifted by one', async () => {
		const stored = rows(1, 150)
		const { list } = backed(stored)
		await list.loadFirst('all')
		stored.unshift({ id: 999 })
		await list.loadMore()
		expect(ids(list.items.value)).toEqual(ids(rows(1, 150)))
		expect(list.total.value).toBe(151)
		// One row short of the total, and still finished: asking again for a
		// page that does not exist would never end.
		expect(list.hasMore.value).toBe(false)
	})

	it('stops when the server runs out before its own total', async () => {
		const { list, requests } = manual()
		const first = list.loadFirst('all')
		requests[0]!.answer(rows(1, 100), 150)
		await first
		const more = list.loadMore()
		requests[1]!.answer([], 150)
		await more
		expect(list.hasMore.value).toBe(false)
	})

	it('discards the answer to a filter that has been replaced', async () => {
		const { list, requests } = manual()
		const slow = list.loadFirst('draft')
		const fast = list.loadFirst('confirmed')
		requests[1]!.answer(rows(50, 1), 1)
		await fast
		requests[0]!.answer(rows(1, 2), 2)
		await slow
		expect(ids(list.items.value)).toEqual([50])
		expect([list.total.value, list.loading.value]).toEqual([1, false])
	})

	it('discards a page of a list that has been replaced meanwhile', async () => {
		const { list, requests } = manual()
		const first = list.loadFirst('all')
		requests[0]!.answer(rows(1, 100), 200)
		await first
		const more = list.loadMore()
		const next = list.loadFirst('draft')
		expect(list.loadingMore.value).toBe(false)
		requests[2]!.answer(rows(500, 1), 1)
		await next
		requests[1]!.answer(rows(101, 100), 200)
		await more
		expect(ids(list.items.value)).toEqual([500])
	})

	it('does not ask for a further page while anything is loading', async () => {
		const { list, requests } = manual()
		const first = list.loadFirst('all')
		await list.loadMore()
		expect(requests).toHaveLength(1)
		requests[0]!.answer(rows(1, 100), 300)
		await first
		list.loadMore()
		list.loadMore()
		expect(requests).toHaveLength(2)
	})

	it('re-reads as many rows as are loaded, in one request', async () => {
		const { list, fetch } = backed(rows(1, 300))
		await list.loadFirst('all')
		await list.loadMore()
		await list.refreshWindow()
		expect(fetch).toHaveBeenLastCalledWith('all', { offset: 0, limit: 200 })
		expect(list.items.value).toHaveLength(200)
		expect(list.hasMore.value).toBe(true)
	})

	it('never re-reads less than a page, nor more than the server allows', async () => {
		const { list, fetch } = backed(rows(1, 900))
		await list.refreshWindow('all')
		expect(fetch).toHaveBeenLastCalledWith('all', { offset: 0, limit: PAGE_SIZE })
		for (let i = 0; i < 6; i++) {
			await list.loadMore()
		}
		expect(list.items.value).toHaveLength(700)
		await list.refreshWindow()
		expect(fetch).toHaveBeenLastCalledWith('all', { offset: 0, limit: 500 })
		await list.loadMore()
		expect(ids(list.items.value)).toEqual(ids(rows(1, 600)))
	})

	it('has nothing to re-read before the first load', async () => {
		const { list, fetch } = backed(rows(1, 3))
		await list.refreshWindow()
		expect(fetch).not.toHaveBeenCalled()
	})

	it('keeps its rows when re-reading or extending fails, and can go on', async () => {
		const { list, requests } = manual()
		const first = list.loadFirst('all')
		requests[0]!.answer(rows(1, 100), 200)
		await first
		const refresh = list.refreshWindow()
		requests[1]!.fail()
		await expect(refresh).rejects.toThrow('offline')
		const more = list.loadMore()
		requests[2]!.fail()
		await expect(more).rejects.toThrow('offline')
		expect(list.items.value).toHaveLength(100)
		expect([list.failed.value, list.loading.value, list.loadingMore.value, list.hasMore.value])
			.toEqual([true, false, false, true])
		const again = list.loadMore()
		requests[3]!.answer(rows(101, 100), 200)
		await again
		expect(list.items.value).toHaveLength(200)
		expect(list.failed.value).toBe(false)
	})

	it('shows no rows of the old filter when the new one fails to load', async () => {
		const { list, requests } = manual()
		const first = list.loadFirst('all')
		requests[0]!.answer(rows(1, 2), 2)
		await first
		const next = list.loadFirst('draft')
		requests[1]!.fail()
		await expect(next).rejects.toThrow('offline')
		expect([list.items.value, list.total.value, list.failed.value]).toEqual([[], 0, true])
	})

	it('keeps quiet about the failure of a request nobody waits for any more', async () => {
		const { list, requests } = manual()
		const slow = list.loadFirst('draft')
		const fast = list.loadFirst('all')
		requests[1]!.answer(rows(1, 1), 1)
		await fast
		requests[0]!.fail()
		await expect(slow).resolves.toBeUndefined()
		expect(list.failed.value).toBe(false)
	})
})
