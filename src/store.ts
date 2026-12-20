import { computed, onBeforeUnmount, ref } from 'vue'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import type { BookingListParams, BookingSummary, MessageListParams, MessageSummary, Summary, TripSummary } from './api'
import {
	fetchBooking,
	fetchMessage,
	fetchSummary,
	fetchTrip,
	listBookings,
	listCalendarBookings,
	listMessages,
	listTrips,
} from './api'
import { decodeHtmlEntities } from './bookings'
import { createCalendarRange } from './calendarRange'
import { createDetailLoader } from './detailLoader'
import { latestOnly } from './latest'
import { createListWindow } from './listWindow'
import { route } from './navigation'
import { tripRows } from './trips'

/**
 * The app's shared data: what has been loaded, and how to reload it.
 *
 * Module-level refs rather than provide/inject or prop threading: the views, the
 * detail sidebar and the dialogs share them, and the app mounts once.
 *
 * Nothing here holds every booking or message. The server filters, sorts and
 * counts; this keeps the loaded part of each list, the month on the calendar,
 * the open record and the counts. Trips are few and slim, so those are all here.
 *
 * The loading logic is in listWindow.ts, calendarRange.ts and detailLoader.ts,
 * where it is tested. Wording lives in `labels.ts`, what is open in
 * `navigation.ts`.
 */

export const summary = ref<Summary>({
	draftBookings: 0,
	messagesNeedingAttention: 0,
	possibleDuplicates: 0,
	bookingTypes: [],
	messages: 0,
	bookings: 0,
})
export const trips = ref<TripSummary[]>([])
export const loading = ref(true)

export const bookingsWindow = createListWindow<BookingSummary, BookingListParams>(listBookings)
export const messagesWindow = createListWindow<MessageSummary, MessageListParams>(listMessages)
export const calendarRange = createCalendarRange(listCalendarBookings)

const detailLoader = createDetailLoader(async (type, id) => {
	switch (type) {
	case 'booking':
		return { type, data: await fetchBooking(id) }
	case 'trip':
		return { type, data: await fetchTrip(id) }
	case 'message':
		return { type, data: await fetchMessage(id) }
	}
})
/** What the detail panel shows. */
export const detail = detailLoader.state
export const loadDetail = detailLoader.load
export const detailSettled = detailLoader.settled

/**
 * Wait for loads to finish and say so, once, if any of them failed.
 * @param work the loads
 */
export const reportFailure = async (...work: Promise<void>[]): Promise<void> => {
	const results = await Promise.allSettled(work)
	if (results.some((result) => result.status === 'rejected')) {
		showError(t('travelmanager', 'Could not load travel data'))
	}
}

// Two actions in a row start two reloads whose responses can settle in either
// order; only the latest may write.
const sharedTurn = latestOnly()

const loadShared = async (): Promise<void> => {
	const isLatest = sharedTurn()
	try {
		const [counts, allTrips] = await Promise.all([fetchSummary(), listTrips()])
		if (isLatest()) {
			summary.value = counts
			trips.value = allTrips
		}
	} catch (e) {
		if (isLatest()) {
			throw e
		}
	}
}

// How the view on screen re-reads what it shows. One view is mounted at a time.
let refreshView: (() => Promise<void>) | null = null

/**
 * Have reload() re-read this view for as long as it is mounted. Call in setup.
 * @param refresh re-reads what the view shows
 */
export const useViewRefresh = (refresh: () => Promise<void>): void => {
	refreshView = refresh
	onBeforeUnmount(() => {
		// The next view may have registered already.
		if (refreshView === refresh) {
			refreshView = null
		}
	})
}

const loadingTurn = latestOnly()

const whileLoading = async (...work: Promise<void>[]): Promise<void> => {
	const isLatest = loadingTurn()
	loading.value = true
	await reportFailure(...work)
	if (isLatest()) {
		loading.value = false
	}
}

/** What the shell needs at the start. The view and the panel load their own. */
export const loadInitial = (): Promise<void> => whileLoading(loadShared())

/** Re-read everything on screen: the counts, the trips, the view and the panel. */
export const reload = (): Promise<void> => {
	const open = route.value.detail
	calendarRange.clear()
	return whileLoading(
		loadShared(),
		refreshView?.() ?? Promise.resolve(),
		open === null ? Promise.resolve() : loadDetail(open.type, open.id),
	)
}

/**
 * Trips with their derived dates and period. Computed once and shared: the Trips
 * grid, the trip picker and the calendar then describe a trip identically.
 */
export const allTripRows = computed(() => tripRows(trips.value))

/** Trip names by id: a booking row carries only its trip's id. */
export const tripNames = computed(() => Object.fromEntries(
	trips.value.map((trip) => [trip.id, decodeHtmlEntities(trip.name)]),
))

/** Trip colours by id, for the same reason. */
export const tripColors = computed(() => Object.fromEntries(
	trips.value.map((trip) => [trip.id, trip.color]),
))

/** Only offer type filters that exist — an empty "Car rental" filter is a dead end. */
export const availableTypes = computed(() => summary.value.bookingTypes)

// Navigation counters: what awaits you, not totals.
export const draftBookingCount = computed(() => summary.value.draftBookings)
export const attentionCount = computed(() => summary.value.messagesNeedingAttention)
