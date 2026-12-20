import { computed, ref, shallowRef } from 'vue'
import type { ComputedRef, Ref } from 'vue'
import type { Page } from './api'
import { latestOnly } from './latest'

/** Rows per request. The server's own default, and at most 500 there. */
export const PAGE_SIZE = 100
const MAX_PAGE = 500

export interface PageRange {
	offset: number
	limit: number
}

/**
 * The loaded part of a list the server filters, sorts and counts.
 *
 * Free of @nextcloud/* imports so it stays unit-testable. Every load rejects
 * when it fails and is still the latest, so the caller decides how to say so; a
 * load that a newer one has overtaken settles quietly.
 */
export interface ListWindow<T, P> {
	items: Ref<T[]>
	/** Rows matching the filter on the server, loaded or not. */
	total: Ref<number>
	/** The first page, or a re-read of the window, is on its way. */
	loading: Ref<boolean>
	/** A further page is on its way. */
	loadingMore: Ref<boolean>
	/** The last load failed. */
	failed: Ref<boolean>
	hasMore: ComputedRef<boolean>
	/** Start over with a new filter or order. */
	loadFirst: (params: P) => Promise<void>
	/** Append the next page. Does nothing while anything is loading. */
	loadMore: () => Promise<void>
	/** Re-read the rows already loaded, keeping them on screen meanwhile. */
	refreshWindow: (params?: P) => Promise<void>
}

/**
 * @param fetchPage reads one page
 */
export const createListWindow = <T extends { id: number }, P>(
	fetchPage: (params: P, range: PageRange) => Promise<Page<T>>,
): ListWindow<T, P> => {
	const items = shallowRef<T[]>([])
	const total = ref(0)
	const loading = ref(false)
	const loadingMore = ref(false)
	const failed = ref(false)
	const turn = latestOnly()
	let current: { params: P } | null = null
	// Where the next page starts on the server. Not items.length: a row that
	// moved between two pages is dropped or missed here, and counting loaded rows
	// would then ask for the same last page for ever.
	const nextOffset = ref(0)

	const hasMore = computed(() => nextOffset.value < total.value)

	const replace = async (params: P, limit: number, keepOnFailure: boolean): Promise<void> => {
		const isLatest = turn()
		current = { params }
		loading.value = true
		// Whatever page was on its way belongs to the window being replaced.
		loadingMore.value = false
		try {
			const page = await fetchPage(params, { offset: 0, limit })
			if (isLatest()) {
				items.value = page.items
				total.value = page.total
				nextOffset.value = page.items.length
				failed.value = false
			}
		} catch (e) {
			if (isLatest()) {
				failed.value = true
				if (!keepOnFailure) {
					// The rows on screen answer a different filter.
					items.value = []
					total.value = 0
					nextOffset.value = 0
				}
				throw e
			}
		} finally {
			if (isLatest()) {
				loading.value = false
			}
		}
	}

	const loadMore = async (): Promise<void> => {
		if (current === null || loading.value || loadingMore.value || !hasMore.value) {
			return
		}
		const isLatest = turn()
		loadingMore.value = true
		try {
			const offset = nextOffset.value
			const page = await fetchPage(current.params, { offset, limit: PAGE_SIZE })
			if (isLatest()) {
				// A row added on the server meanwhile pushes the last loaded one
				// onto this page as well.
				const known = new Set(items.value.map((item) => item.id))
				items.value = [...items.value, ...page.items.filter((item) => !known.has(item.id))]
				total.value = page.total
				// An empty page means the list ended earlier than its total said.
				nextOffset.value = page.items.length === 0 ? page.total : offset + page.items.length
				failed.value = false
			}
		} catch (e) {
			if (isLatest()) {
				failed.value = true
				throw e
			}
		} finally {
			if (isLatest()) {
				loadingMore.value = false
			}
		}
	}

	return {
		items,
		total,
		loading,
		loadingMore,
		failed,
		hasMore,
		loadFirst: (params) => replace(params, PAGE_SIZE, false),
		loadMore,
		refreshWindow: async (params) => {
			const next = params ?? current?.params
			if (next !== undefined) {
				await replace(next, Math.min(MAX_PAGE, Math.max(PAGE_SIZE, items.value.length)), true)
			}
		},
	}
}
