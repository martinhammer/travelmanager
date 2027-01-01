import { describe, expect, it } from 'vitest'
import type { UpdateState } from '../../src/api'
import { updateState } from '../../src/updates'

describe('updateState', () => {
	const of = (...states: UpdateState[]) => updateState(states.map((state) => ({ state })))

	it('is the first of pending, applied and rejected that the email has', () => {
		expect(of('rejected', 'applied', 'pending')).toBe('pending')
		expect(of('rejected', 'applied')).toBe('applied')
		expect(of('rejected', 'rejected')).toBe('rejected')
		expect(of()).toBeNull()
	})
})
