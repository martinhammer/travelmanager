import { onBeforeUnmount, ref, watch } from 'vue'
import type { Ref } from 'vue'

/**
 * Load the next page when the end of a list comes into view.
 *
 * Bind the returned ref to an element after the last row. The observer's root is
 * the viewport, so it does not matter which element scrolls: the content area on
 * a wide window, the page on a phone, a dialog. To load ahead of the end, give the
 * element height (.tm-list-sentinel) rather than the observer a rootMargin: that
 * only grows the viewport, and a scrolling element in between still clips.
 * @param list the list to extend
 * @param list.items its rows, replaced by a new array on every successful load
 * @param list.hasMore whether there is a next page
 * @param list.loading whether the list itself is being replaced
 * @param loadMore loads the next page, and does not reject
 */
export const useLoadMore = (
	list: { items: Ref<unknown[]>, hasMore: Ref<boolean>, loading: Ref<boolean> },
	loadMore: () => Promise<unknown>,
): Ref<HTMLElement | null> => {
	const sentinel = ref<HTMLElement | null>(null)
	let observer: IntersectionObserver | null = null

	const disconnect = (): void => {
		observer?.disconnect()
		observer = null
	}

	const observe = (): void => {
		disconnect()
		if (sentinel.value === null || !list.hasMore.value || list.loading.value) {
			return
		}
		observer = new IntersectionObserver((entries) => {
			if (entries.some((entry) => entry.isIntersecting)) {
				// One load per observer. Rows arriving arm the next one, so a failed
				// load is not repeated for as long as the list's end is on screen.
				disconnect()
				loadMore()
			}
		})
		observer.observe(sentinel.value)
	}

	// Observing afresh reports the current position, so a page too short to push
	// the end out of view is followed by the next. Post, to measure the new rows.
	watch([sentinel, list.items, list.hasMore, list.loading], observe, { flush: 'post' })
	onBeforeUnmount(disconnect)

	return sentinel
}
