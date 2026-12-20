import { nextTick, watch } from 'vue'
import type { LoadedDetail } from './detailLoader'
import { route } from './navigation'
import { detail, detailSettled } from './store'

/**
 * Tell a list which record was just opened over it, so it can drop a remembered
 * filter that hides that record. Call in setup.
 *
 * Once per opening, never when the open record is re-read: confirming a draft
 * while filtered to drafts must not throw the queue back to All.
 * @param opened gets the record, as the panel has just loaded it
 * @return done when the record open at the time of the call has been passed on
 */
export const useOpenedRecord = (opened: (record: LoadedDetail) => void): Promise<void> => {
	let first: Promise<void> | null = null

	const tell = async (target: typeof route.value.detail): Promise<void> => {
		if (target === null) {
			return
		}
		// The panel starts the load when it is drawn, which is after this view.
		await nextTick()
		await detailSettled()
		const loaded = detail.value
		if (route.value.detail === target
			&& loaded?.type === target.type && loaded.id === target.id && loaded.record !== null) {
			opened(loaded.record)
		}
	}

	watch(() => route.value.detail, (target) => {
		const told = tell(target)
		first ??= told
	}, { immediate: true })

	return first ?? Promise.resolve()
}
