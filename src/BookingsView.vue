<script setup lang="ts">
import { watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import ContentDuplicateIcon from 'vue-material-design-icons/ContentDuplicate.vue'
import EmailEditOutlineIcon from 'vue-material-design-icons/EmailEditOutline.vue'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { t } from '@nextcloud/l10n'
import {
	type BookingSort,
	BOOKING_COLUMNS,
	bookingListParams,
	bookingSpan,
	decodeHtmlEntities,
	passesReviewFilter,
} from './bookings'
import GridSortMenu from './GridSortMenu.vue'
import RefreshButton from './RefreshButton.vue'
import ListFooter from './ListFooter.vue'
import { formatTimestamp, nextSortDirection, sortMarker } from './grid'
import { bookingStatusLabel, reviewStateLabel, travelSortLabel, typeName } from './labels'
import { bookingsList, isOpen, openDetail } from './navigation'
import { availableTypes, bookingsWindow, summary, tripColors, tripNames } from './store'
import { useListView } from './useListView'
import { useOpenedRecord } from './useOpenedRecord'

// Kept in navigation.ts, so the filters and the order survive a visit to
// another view.
const { filter, type, sort, direction } = bookingsList

// A remembered type whose last booking has gone would filter the list to
// nothing, and with fewer than two types the chip row that could clear it is
// hidden. Immediate, because that can happen while this view is not mounted.
watch(availableTypes, (types) => {
	if (type.value !== 'all' && !types.includes(type.value)) {
		type.value = 'all'
	}
}, { immediate: true })

const { items, loading, failed } = bookingsWindow

// After the reset above, so a type that is gone is never asked for.
useListView(bookingsWindow, () => bookingListParams({
	filter: filter.value,
	type: type.value,
	sort: sort.value,
	direction: direction.value,
}), [filter, type, sort, direction])

// The filters are remembered across views, so they can hide the booking just
// opened from another one. Opening it outranks them: whichever hides it goes
// back to all. Its row can still be further down than the loaded ones.
useOpenedRecord((record) => {
	if (record.type !== 'booking') {
		return
	}
	const { booking, duplicates, updates } = record.data
	const hasPendingUpdate = updates.some((update) => update.state === 'pending')
	if (!passesReviewFilter(filter.value, booking, duplicates.length > 0, hasPendingUpdate)) {
		filter.value = 'all'
	}
	if (type.value !== 'all' && type.value !== booking.type) {
		type.value = 'all'
	}
})

const tripNameFor = (tripId: number | null): string =>
	tripId === null ? '' : (tripNames.value[tripId] ?? '')

const tripColorFor = (tripId: number | null): string | null =>
	tripId === null ? null : (tripColors.value[tripId] ?? null)

// Literal t() calls so the strings are extractable; order and default direction
// come from BOOKING_COLUMNS so the two cannot drift apart.
const columnLabels: Record<BookingSort, string> = {
	title: t('travelmanager', 'Title'),
	trip: t('travelmanager', 'Trip'),
	type: t('travelmanager', 'Type'),
	provider: t('travelmanager', 'Provider'),
	reference: t('travelmanager', 'Reference'),
	travel: t('travelmanager', 'Travel dates'),
	added: t('travelmanager', 'Added'),
	reviewState: t('travelmanager', 'Status'),
}

const columns = BOOKING_COLUMNS.map((column) => ({ key: column.key, label: columnLabels[column.key] }))

// The Travel dates heading cycles three modes, and the ▲/▼/◆ marker is
// aria-hidden, so the heading says in words which one is applied.
const headingTitle = (column: BookingSort): string | undefined =>
	column === 'travel' && sort.value === 'travel' ? travelSortLabel(direction.value) : undefined

const onSortColumn = (column: BookingSort): void => {
	direction.value = nextSortDirection(BOOKING_COLUMNS, column, sort.value, direction.value)
	sort.value = column
}

const filters: { key: string, label: string }[] = [
	{ key: 'all', label: t('travelmanager', 'All') },
	// One queue for everything that asks for you; each row says why it is there.
	{ key: 'review', label: t('travelmanager', 'To review') },
	{ key: 'settled', label: t('travelmanager', 'Confirmed') },
	{ key: 'put_away', label: t('travelmanager', 'Archived & discarded') },
]

// On a phone the navigation is a closed drawer, so Refresh moves here.
const isMobile = useIsMobile()
</script>

<template>
	<div class="tm-content tm-grid-view">
		<div class="tm-toolbar">
			<h2 class="tm-toolbar-heading">
				{{ t('travelmanager', 'Bookings') }}
			</h2>
			<!-- The headings, for when they are hidden (compact only). Names the
			     travel mode in words, as the heading's tooltip does. -->
			<GridSortMenu :columns="columns"
				:sort="sort"
				:direction="direction"
				:describe="headingTitle('travel')"
				@select="onSortColumn($event as BookingSort)" />
			<!-- Display controls first (sort), then actions (Refresh, and on Trips
			     "New trip"); grid.css keeps the group together at the end. -->
			<RefreshButton v-if="isMobile" />
		</div>
		<div class="tm-chips">
			<NcButton v-for="chip in filters"
				:key="chip.key"
				:variant="filter === chip.key ? 'primary' : 'tertiary'"
				@click="filter = chip.key">
				{{ chip.label }}
			</NcButton>
		</div>
		<div v-if="availableTypes.length > 1" class="tm-chips">
			<NcButton :variant="type === 'all' ? 'secondary' : 'tertiary'" @click="type = 'all'">
				{{ t('travelmanager', 'All types') }}
			</NcButton>
			<NcButton v-for="value in availableTypes"
				:key="value"
				:variant="type === value ? 'secondary' : 'tertiary'"
				@click="type = value">
				{{ typeName(value) }}
			</NcButton>
		</div>
		<NcEmptyContent v-if="failed && items.length === 0"
			:name="t('travelmanager', 'Could not load the bookings')"
			:description="t('travelmanager', 'Refresh to try again.')" />
		<NcEmptyContent v-else-if="!loading && items.length === 0"
			:name="summary.bookings === 0 ? t('travelmanager', 'Nothing here yet') : t('travelmanager', 'Nothing matches these filters')"
			:description="summary.bookings === 0
				? t('travelmanager', 'Travel bookings extracted from your mailbox will appear here as drafts.')
				: t('travelmanager', 'Try a different filter to see your other bookings.')" />

		<!-- A grid, not a <table>: the headings are plain buttons, since table ARIA
		     would promise a structure the markup lacks. Rows do not expand — a
		     booking is shown and acted on in the detail panel, which is strictly
		     richer than the row body used to be and is the only place carrying the
		     trail back to the source email. -->
		<div v-if="items.length > 0" :class="['tm-row-summary', 'tm-grid-header', $style.columns]">
			<button v-for="column in columns"
				:key="column.key"
				type="button"
				:class="['tm-column-heading', { 'tm-column-heading-active': sort === column.key }]"
				:title="headingTitle(column.key)"
				@click="onSortColumn(column.key)">
				<span class="tm-heading-label">{{ column.label }}</span>
				<span class="tm-sort-marker" aria-hidden="true">
					{{ sortMarker(sort, column.key, direction) }}
				</span>
			</button>
		</div>
		<ol v-if="items.length > 0" class="tm-rows">
			<li v-for="item in items" :key="item.id">
				<!-- The click handler on the row is a mouse convenience; the title
				     button is the real control, so the row stays keyboard- and
				     screen-reader-operable without claiming to be a widget it is not. -->
				<div :class="['tm-row', 'tm-row-summary', $style.columns, {
						'tm-muted': item.reviewState === 'discarded' || item.reviewState === 'archived',
						'tm-row-selected': isOpen('booking', item.id),
					}]"
					@click="openDetail('booking', item.id)">
					<!-- The mark goes on the identity, not in the Status column:
					     status is what the email said, review state is what you
					     decided, and "there may be two of these" is a third,
					     orthogonal thing — about whether the row is one row at all.
					     Beside the button rather than inside it, because the title
					     truncates with an ellipsis and an icon within it would be the
					     first thing clipped, exactly on the long titles where it
					     matters. It carries its own label, so it is named either way. -->
					<span class="tm-cell-name">
						<button type="button"
							class="tm-cell-text tm-open-link"
							@click.stop.prevent="openDetail('booking', item.id)">
							{{ item.title ? decodeHtmlEntities(item.title) : typeName(item.type) }}
						</button>
						<EmailEditOutlineIcon v-if="item.hasPendingUpdate"
							:class="$style.mark"
							:size="16"
							:title="t('travelmanager', 'Update to review')" />
						<ContentDuplicateIcon v-if="item.hasPossibleDuplicate"
							:class="$style.mark"
							:size="16"
							:title="t('travelmanager', 'May be the same as another booking')" />
					</span>
					<!-- The trip's colour, exactly as on the Trips grid, so the same trip
					     is recognisable from either list. The swatch is present but
					     invisible when that trip has no colour, so names line up down
					     the column; a booking with no trip at all has nothing to align
					     with and gets an empty cell. -->
					<span v-if="item.tripId !== null" class="tm-cell-name">
						<span class="tm-swatch"
							:class="{ 'tm-swatch-none': !tripColorFor(item.tripId) }"
							:style="{ backgroundColor: tripColorFor(item.tripId) ?? undefined }" />
						<span class="tm-cell-text">{{ tripNameFor(item.tripId) }}</span>
					</span>
					<span v-else class="tm-cell-text" />
					<!-- A lozenge, matching the type lozenges on a trip row. -->
					<span class="tm-badges tm-cell-status">
						<span class="tm-badge">{{ typeName(item.type) }}</span>
					</span>
					<span class="tm-cell-text">{{ item.provider }}</span>
					<span class="tm-cell-text">{{ item.bookingReference }}</span>
					<span class="tm-cell-meta">{{ bookingSpan(item) }}</span>
					<span class="tm-cell-meta">{{ formatTimestamp(item.createdAt) }}</span>
					<span class="tm-badges tm-cell-status">
						<!-- Provider-side status only when it isn't the plain 'active'
						     case; the two axes are orthogonal, so both can show. -->
						<span v-if="item.status !== 'active'" class="tm-badge tm-badge-warning">
							{{ bookingStatusLabel(item.status) }}
						</span>
						<span class="tm-badge">{{ reviewStateLabel(item.reviewState) }}</span>
					</span>
				</div>
			</li>
		</ol>
		<ListFooter :list="bookingsWindow" />
	</div>
</template>

<style module>
/* Warning colour, but not warning iconography: a possible duplicate
   and a proposed update are questions, not faults, and often benign ones. A triangle here would spend the
   same alarm the Messages notices use for real failures. Never shrinks — the
   title beside it is what gives way.

   --color-warning-text, NOT --color-warning: the two are a background/foreground
   pair, and the plain token is the *background* half (#FFEEC5 on light, #3D3010
   on dark). Used as a colour it renders near-white on white. The -text half
   inverts with the theme, so this stays readable in both. Same pairing as
   .tm-badge-warning in grid.css. */
.mark {
	flex-shrink: 0;
	color: var(--color-warning-text, #8a6d00);
}

/* Title takes the lion's share; Trip and Provider stretch too, since trip and
   supplier names vary far more in length than a type, a reference or a date.
   Fixed widths elsewhere, not auto: every row is its own grid container, so
   content-sized columns would land at a different x on each row. */
.columns {
	grid-template-columns: minmax(0, 3fr) minmax(0, 2fr) 110px minmax(0, 2fr) 140px 190px 165px 135px;
}

/* Columns drop as space runs out, least-scanned first. The heading row and the
   data rows have their cells in the same order, so one set of nth-child rules
   hides a column in both.

   Steps are measured on the space the grid has (the `tm-grid` container in
   grid.css), not the window: the detail sidebar narrows the content without
   changing the viewport, and a media query never noticed. Each step is an
   exclusive range, so no step has to undo another's `display: none`. Each
   threshold is that step's fixed widths, gaps and row padding plus a sensible
   floor for the title.

   The doubled class is load-bearing, in all three views: the headings also
   match `.tm-grid-header .tm-column-heading { display: flex }` in grid.css,
   which is (0,2,0) like a single-class rule here, and grid.css lands later in
   the built CSS — so the tie went to it and the headings never hid. (0,3,0)
   wins on specificity, whatever order the chunks come in. */
@container tm-grid (800px <= width < 1150px) {
	.columns.columns {
		grid-template-columns: minmax(0, 3fr) minmax(0, 2fr) 110px minmax(0, 2fr) 190px 135px;
	}

	/* Reference, Added — both are lookups rather than things you scan. */
	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(7) {
		display: none;
	}
}

@container tm-grid (600px <= width < 800px) {
	.columns.columns {
		grid-template-columns: minmax(0, 1fr) 190px 135px;
	}

	/* Trip, Type, Provider — the title usually names the latter two anyway
	   ("AMS → SOU"), and the trip is one click away in the Trips view. Reference
	   and Added, as in the step above. */
	.columns.columns > *:nth-child(2),
	.columns.columns > *:nth-child(3),
	.columns.columns > *:nth-child(4),
	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(7) {
		display: none;
	}
}

/* Compact: a two-line card. Line one says which booking (title, with its
   duplicate mark) and where it stands (status); line two when, which trip, and
   what kind. Provider, Reference and Added are one tap away in the panel.
   Same cells, same order as the heading — only the placement changes.
   Two auto columns at the end, so status and type each take only their own
   width rather than sharing the wider of the two (see MessagesView).
   600px: keep in step with the compact block in grid.css. */
@container tm-grid (width < 600px) {
	.columns.columns {
		grid-template-columns: max-content minmax(0, 1fr) auto auto;
		grid-template-areas:
			'title  title title status'
			'travel trip  type  type';
	}

	.columns.columns > *:nth-child(1) { grid-area: title; }
	.columns.columns > *:nth-child(2) { grid-area: trip; }
	.columns.columns > *:nth-child(6) { grid-area: travel; }

	.columns.columns > *:nth-child(3) {
		grid-area: type;
		justify-self: end;
	}

	.columns.columns > *:nth-child(8) {
		grid-area: status;
		justify-self: end;
	}

	.columns.columns > *:nth-child(4),
	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(7) {
		display: none;
	}
}
</style>
