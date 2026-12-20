import { describe, expect, it } from 'vitest'
import type { LoadedDetail } from '../../src/detailLoader'
import { createDetailLoader } from '../../src/detailLoader'

const record = (title: string): LoadedDetail =>
	({ type: 'booking', data: { booking: { title } } }) as unknown as LoadedDetail

const manual = () => {
	const requests: { id: number, resolve: (r: LoadedDetail) => void, reject: (e: unknown) => void }[] = []
	const loader = createDetailLoader((type, id) => new Promise((resolve, reject) => {
		requests.push({ id, resolve, reject })
	}))
	return { loader, requests }
}

describe('createDetailLoader', () => {
	it('goes from loading to the record', async () => {
		const { loader, requests } = manual()
		const load = loader.load('booking', 1)
		expect(loader.state.value).toEqual({ type: 'booking', id: 1, status: 'loading', record: null })
		requests[0]!.resolve(record('a'))
		await load
		expect(loader.state.value).toMatchObject({ status: 'ready', record: record('a') })
	})

	it('keeps the record on screen while it is re-read, and after that fails', async () => {
		const { loader, requests } = manual()
		const first = loader.load('booking', 1)
		requests[0]!.resolve(record('a'))
		await first
		const again = loader.load('booking', 1)
		expect(loader.state.value).toMatchObject({ status: 'ready', record: record('a') })
		requests[1]!.reject(new Error('offline'))
		await expect(again).rejects.toThrow('offline')
		expect(loader.state.value).toMatchObject({ status: 'ready', record: record('a') })
	})

	it('tells a record that is gone from one that could not be loaded', async () => {
		const { loader, requests } = manual()
		const gone = loader.load('booking', 1)
		requests[0]!.reject({ response: { status: 404 } })
		await gone
		expect(loader.state.value?.status).toBe('missing')
		const broken = loader.load('booking', 2)
		requests[1]!.reject({ response: { status: 500 } })
		await expect(broken).rejects.toBeTruthy()
		expect(loader.state.value?.status).toBe('failed')
	})

	it('ignores the answer for a record that was left', async () => {
		const { loader, requests } = manual()
		const left = loader.load('booking', 1)
		const open = loader.load('trip', 1)
		requests[1]!.resolve(record('open'))
		await open
		requests[0]!.resolve(record('left'))
		await left
		expect(loader.state.value).toMatchObject({ type: 'trip', record: record('open') })
	})
})
