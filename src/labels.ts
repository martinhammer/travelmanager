import { t } from '@nextcloud/l10n'
import type { BookingBase, ReviewState, Trip, TripType } from './api'
import { bookingSpan, decodeHtmlEntities } from './bookings'
import { formatSpan } from './grid'
import { allTripRows } from './store'
import { isTripType } from './trips'

/**
 * How the domain is worded, in one place.
 *
 * Unlike bookings.ts / trips.ts / messages.ts this module *does* import
 * `@nextcloud/l10n`, so it is not unit-testable standalone (§7) — that is the
 * trade for having every view say the same thing. Keep logic out of it: anything
 * with a decision in it belongs in a pure module and gets tested there.
 */

/**
 * Singular, and used for the Type column and the type filter chips alike.
 * @param type the booking type slug
 */
export const typeName = (type: string): string => {
	switch (type) {
	case 'flight':
		return t('travelmanager', 'Flight')
	case 'accommodation':
		return t('travelmanager', 'Accommodation')
	case 'car_rental':
		return t('travelmanager', 'Car rental')
	case 'train':
		return t('travelmanager', 'Train')
	case 'bus':
		return t('travelmanager', 'Bus')
	default:
		return type
	}
}

const tripTypeLabels: Record<TripType, string> = {
	work: t('travelmanager', 'Work'),
	leisure: t('travelmanager', 'Leisure'),
}

/**
 * What a trip is for. Null — a trip nobody has classified — has no wording at
 * all rather than an "Unspecified" label: the lozenge is simply absent, which
 * says the same thing without occupying a row.
 * @param type the trip type, or null
 */
export const tripTypeLabel = (type: string | null): string =>
	isTripType(type) ? tripTypeLabels[type] : ''

const reviewStateLabels: Record<string, string> = {
	draft: t('travelmanager', 'Draft'),
	confirmed: t('travelmanager', 'Confirmed'),
	discarded: t('travelmanager', 'Discarded'),
	archived: t('travelmanager', 'Archived'),
}

export const reviewStateLabel = (state: string): string => reviewStateLabels[state] ?? state

// The other state axis: a fact about the booking, set from the email.
const bookingStatusLabels: Record<string, string> = {
	active: t('travelmanager', 'Active'),
	cancelled: t('travelmanager', 'Cancelled'),
	superseded: t('travelmanager', 'Superseded'),
}

export const bookingStatusLabel = (status: string): string => bookingStatusLabels[status] ?? status

// What became of a PDF attachment when its email was read.
const attachmentOutcomeLabels: Record<string, string> = {
	read: t('travelmanager', 'Read'),
	no_text: t('travelmanager', 'No text'),
	encrypted: t('travelmanager', 'Encrypted'),
	failed: t('travelmanager', 'Unreadable'),
	crashed: t('travelmanager', 'Skipped'),
	too_large: t('travelmanager', 'Too large'),
	too_many: t('travelmanager', 'Not read'),
	disabled: t('travelmanager', 'Not read'),
}

export const attachmentOutcomeLabel = (outcome: string): string => attachmentOutcomeLabels[outcome] ?? outcome

/**
 * Button label + success toast per target review state. Keeping them together
 * means adding a state is a single edit here plus one in reviewActions().
 */
export const reviewLabels: Record<ReviewState, { action: string, done: string }> = {
	// 'Restore' rather than 'Move to drafts': draft is only ever *targeted* by
	// undoing a discard, so the label names the act, not the state.
	draft: { action: t('travelmanager', 'Restore'), done: t('travelmanager', 'Booking restored to drafts') },
	confirmed: { action: t('travelmanager', 'Confirm'), done: t('travelmanager', 'Booking confirmed') },
	discarded: { action: t('travelmanager', 'Discard'), done: t('travelmanager', 'Booking discarded') },
	archived: { action: t('travelmanager', 'Archive'), done: t('travelmanager', 'Booking archived') },
}

/**
 * Decoded so a leftover entity reads as a character, not as literal markup.
 * @param item the booking to name
 */
/**
 * Restoring an archived booking targets 'confirmed', but it is an undo rather
 * than a fresh confirmation — and it opens no trip picker, so calling it
 * "Confirm" would promise the wrong thing.
 * @param item the booking being acted on
 * @param target the review state the button moves it to
 */
export const actionLabel = (item: BookingBase, target: ReviewState): string =>
	target === 'confirmed' && item.reviewState !== 'draft'
		? t('travelmanager', 'Restore')
		: reviewLabels[target].action

export const bookingLabel = (item: BookingBase): string => decodeHtmlEntities(item.title || item.type)

export const tripLabel = (trip: Trip): string => decodeHtmlEntities(trip.name)

/**
 * One-line description of a booking for the places it appears as a list item
 * rather than a grid row (a trip's contents, the link dialog). 'active' is left
 * out: it is the ordinary case and saying so on every row is noise — only a
 * cancellation or supersession is worth the reader's attention.
 * @param item the booking to describe
 */
export const bookingMeta = (item: BookingBase): string => [
	typeName(item.type),
	reviewStateLabel(item.reviewState),
	item.status === 'active' ? null : bookingStatusLabel(item.status),
	bookingSpan(item) || null,
].filter(Boolean).join(' · ')

/**
 * A trip's dates and size, for choosing between trips in a dialog.
 * @param tripId the trip to describe
 */
export const tripSummary = (tripId: number): string => {
	const row = allTripRows.value.find((r) => r.trip.id === tripId)
	if (row === undefined) {
		return ''
	}
	return [
		formatSpan(row.start, row.end) || null,
		t('travelmanager', '{n} booking(s)', { n: row.bookingCount }),
	].filter(Boolean).join(' · ')
}

/**
 * The Travel dates heading's tooltip, and the sort menu's description of it,
 * on the Bookings and Trips grids alike: the ◆/▼/▲ marker is aria-hidden, and
 * 'smart' is not something an arrow can say.
 * @param direction the mode the column is sorted in
 */
export const travelSortLabel = (direction: 'smart' | 'asc' | 'desc'): string => {
	switch (direction) {
	case 'smart':
		return t('travelmanager', 'Sorted from today: upcoming first, then past, most recent first')
	case 'desc':
		return t('travelmanager', 'Sorted by travel date, latest first')
	case 'asc':
		return t('travelmanager', 'Sorted by travel date, earliest first')
	}
}
