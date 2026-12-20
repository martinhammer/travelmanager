import { shallowRef } from 'vue'
import type { Ref } from 'vue'
import type { BookingDetail, MessageDetail, TripDetail } from './api'
import type { DetailType } from './detail'
import { lastStarted, latestOnly } from './latest'

/** The record a panel shows, with everything it links to. */
export type LoadedDetail =
	| { type: 'booking', data: BookingDetail }
	| { type: 'trip', data: TripDetail }
	| { type: 'message', data: MessageDetail }

export interface DetailState {
	type: DetailType
	id: number
	status: 'loading' | 'ready' | 'missing' | 'failed'
	record: LoadedDetail | null
}

export interface DetailLoader {
	state: Ref<DetailState | null>
	/** Load a record, or re-read it: one already shown stays until the new one is in. */
	load: (type: DetailType, id: number) => Promise<void>
	/** Done when no load is on its way, however the last one ended. */
	settled: () => Promise<void>
}

const isNotFound = (error: unknown): boolean =>
	(error as { response?: { status?: number } } | null)?.response?.status === 404

/**
 * Loads what the detail panel shows. Rejects when a load fails for any reason
 * but the record being gone, which is a state of its own.
 * @param fetchRecord reads one record
 */
export const createDetailLoader = (
	fetchRecord: (type: DetailType, id: number) => Promise<LoadedDetail>,
): DetailLoader => {
	const state = shallowRef<DetailState | null>(null)
	const turn = latestOnly()
	const loads = lastStarted()

	const load = async (type: DetailType, id: number): Promise<void> => {
		const isLatest = turn()
		const shown = state.value?.type === type && state.value.id === id ? state.value.record : null
		if (shown === null) {
			state.value = { type, id, status: 'loading', record: null }
		}
		try {
			const record = await fetchRecord(type, id)
			if (isLatest()) {
				state.value = { type, id, status: 'ready', record }
			}
		} catch (e) {
			if (!isLatest()) {
				return
			}
			if (isNotFound(e)) {
				state.value = { type, id, status: 'missing', record: null }
				return
			}
			state.value = { type, id, status: shown === null ? 'failed' : 'ready', record: shown }
			throw e
		}
	}

	return {
		state,
		load: (type, id) => loads.track(load(type, id)),
		settled: loads.settled,
	}
}
