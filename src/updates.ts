import type { BookingUpdate, UpdateState } from './api'

/**
 * What an email's updates come to, as the server sums them up for a list row: one
 * still waits, else one was applied, else all were rejected.
 * @param updates the open email's updates
 */
export const updateState = (updates: Pick<BookingUpdate, 'state'>[]): UpdateState | null =>
	(['pending', 'applied', 'rejected'] as const).find((state) => updates.some((update) => update.state === state)) ?? null
