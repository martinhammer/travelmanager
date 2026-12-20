import { watch } from 'vue'
import type { WatchSource } from 'vue'
import { lastStarted } from './latest'
import type { ListWindow } from './listWindow'
import { reportFailure, useViewRefresh } from './store'

/**
 * Keep a paged list in step with its view's filters and order, and with
 * reload(). Call in setup.
 * @param list the view's list, which outlives the view
 * @param params the filters and order as they are now
 * @param sources what the params are made of; a change starts the list over
 * @param afterRefresh what else the view re-reads on reload()
 * @return waits until the list is up to date with the filters as they are
 */
export const useListView = <T, P>(
	list: ListWindow<T, P>,
	params: () => P,
	sources: WatchSource[],
	afterRefresh: () => Promise<void> = () => Promise.resolve(),
): (() => Promise<void>) => {
	const loads = lastStarted()
	useViewRefresh(async () => {
		await list.refreshWindow(params())
		await afterRefresh()
	})
	watch(sources, () => {
		loads.track(reportFailure(list.loadFirst(params())))
	})
	// Rows left from the last visit show at once and are brought up to date.
	loads.track(reportFailure(list.refreshWindow(params())))
	return loads.settled
}
