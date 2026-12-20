import { describe, expect, it } from 'vitest'
import { lastStarted, latestOnly } from '../../src/latest'

describe('latestOnly', () => {
	it('lets only the most recent of overlapping calls act', () => {
		const turn = latestOnly()
		const first = turn()
		const second = turn()
		// The first answer settling last must not replace the second's.
		expect(second()).toBe(true)
		expect(first()).toBe(false)
	})

	it('keeps a lone call current for as long as no other starts', () => {
		const turn = latestOnly()
		const only = turn()
		expect(only()).toBe(true)
		expect(only()).toBe(true)
	})

	it('keeps separate counters for separate uses', () => {
		const a = latestOnly()
		const b = latestOnly()
		const fromA = a()
		b()
		expect(fromA()).toBe(true)
	})
})

describe('lastStarted', () => {
	it('waits for work started while waiting, and does not mind a failure', async () => {
		const { track, settled } = lastStarted()
		let finish = (): void => {}
		let done = false
		const failing = track(Promise.reject(new Error('offline')))
		const waiting = settled().then(() => {
			done = true
		})
		track(new Promise<void>((resolve) => {
			finish = resolve
		}))
		await expect(failing).rejects.toThrow('offline')
		await new Promise((resolve) => setTimeout(resolve))
		expect(done).toBe(false)
		finish()
		await waiting
		expect(done).toBe(true)
	})
})
