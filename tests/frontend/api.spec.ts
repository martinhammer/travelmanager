import axios from '@nextcloud/axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { listBookings } from '../../src/api'
import { bookingListParams } from '../../src/bookings'
import { createListWindow } from '../../src/listWindow'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateOcsUrl: (path: string) => path }))

describe('booking list requests', () => {
	beforeEach(() => {
		vi.useFakeTimers({ now: new Date(2026, 7, 14, 23, 30) })
	})
	afterEach(() => {
		vi.useRealTimers()
	})

	it('send the viewer’s date with every page, or the server would sort newest first', async () => {
		const get = vi.mocked(axios.get).mockImplementation(async (url, config) => ({
			data: { ocs: { data: { items: [{ id: config?.params.offset }], total: 2 } } },
		}))
		const list = createListWindow(listBookings)
		await list.loadFirst(bookingListParams({ sort: 'travel', direction: 'smart' }))
		await list.loadMore()
		expect(get.mock.calls.map(([, config]) => [config?.params.today, config?.params.offset]))
			.toEqual([['2026-08-14', 0], ['2026-08-14', 1]])
	})
})
