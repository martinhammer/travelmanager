import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import type { LoadedDetail } from '../../src/detailLoader'
import { createDetailLoader } from '../../src/detailLoader'
import { closeDetail, openDetail } from '../../src/navigation'
import { detail, loadDetail } from '../../src/store'
import { useOpenedRecord } from '../../src/useOpenedRecord'

const server = vi.hoisted(() => ({ version: 0 }))

vi.mock('../../src/store', async () => {
	const { createDetailLoader: create } = await vi.importActual<{ createDetailLoader: typeof createDetailLoader }>('../../src/detailLoader')
	const loader = create(async (type, id) =>
		({ type, data: { id, version: ++server.version } }) as unknown as LoadedDetail)
	return { detail: loader.state, loadDetail: loader.load, detailSettled: loader.settled }
})

const flush = (): Promise<void> => new Promise((resolve) => setTimeout(resolve))

/** Open a record as the app does: the panel loads it once it is drawn. */
const open = async (id: number): Promise<void> => {
	openDetail('booking', id)
	await nextTick()
	loadDetail('booking', id)
	await flush()
}

const mount = (): { opened: ReturnType<typeof vi.fn>, unmount: () => void } => {
	const opened = vi.fn()
	const app = createApp({
		setup() {
			useOpenedRecord(opened)
			return () => null
		},
	})
	app.mount(document.createElement('div'))
	return { opened, unmount: () => app.unmount() }
}

describe('useOpenedRecord', () => {
	beforeEach(() => closeDetail())

	it('tells once per opening, not when the open record is re-read', async () => {
		const { opened, unmount } = mount()
		await open(1)
		expect(opened).toHaveBeenCalledTimes(1)
		await loadDetail('booking', 1)
		await flush()
		expect(opened).toHaveBeenCalledTimes(1)
		unmount()
	})

	it('waits for the new version when a record is opened again', async () => {
		const { opened, unmount } = mount()
		await open(1)
		closeDetail()
		await flush()
		await open(1)
		expect(opened).toHaveBeenCalledTimes(2)
		expect(opened.mock.lastCall?.[0]).toBe(detail.value?.record)
		expect(opened.mock.lastCall?.[0].data.version).toBe(server.version)
		unmount()
	})

	it('tells a list that is mounted with the record already open', async () => {
		openDetail('booking', 2)
		const { opened, unmount } = mount()
		loadDetail('booking', 2)
		await flush()
		expect(opened.mock.lastCall?.[0].data.id).toBe(2)
		unmount()
	})
})
