<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import PaperclipIcon from 'vue-material-design-icons/Paperclip.vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { t } from '@nextcloud/l10n'
import type { MessageDetail, MessageSummary } from './api'
import { discardMessage, fetchMessage, fetchMessageBody, retryMessage } from './api'
import GridSortMenu from './GridSortMenu.vue'
import ListFooter from './ListFooter.vue'
import RefreshButton from './RefreshButton.vue'
import { formatTimestamp, nextSortDirection, sortMarker } from './grid'
import {
	type MessageSort,
	MESSAGE_COLUMNS,
	hasDetails,
	messageDetails,
	messageNotices,
	readAttachments,
	messageStatusLabel,
	passesMessageFilter,
	retryable,
	unresolved,
} from './messages'
import { isOpen, messagesList, openDetail, route } from './navigation'
import { refusalMessage } from './backup'
import { messagesWindow, reload, summary } from './store'
import { useListView } from './useListView'
import { useOpenedRecord } from './useOpenedRecord'

// Kept in navigation.ts, so the filter and the order survive a visit to
// another view.
const { filter, sort, direction } = messagesList

const { items, loading, failed } = messagesWindow

// What an expanded row shows beyond its columns: the model's response and the
// bookings the email made. Kept until the next reload(), which re-reads it for
// the rows that are open.
const details = ref<Record<number, MessageDetail | 'failed'>>({})
const expanded = new Set<number>()

const loadMessage = async (id: number): Promise<void> => {
	try {
		details.value[id] = await fetchMessage(id)
	} catch (e) {
		// Said in the row, where it belongs, as for the raw message below.
		details.value[id] = 'failed'
	}
}

const onRowToggle = (id: number, event: Event): void => {
	if (!(event.target as HTMLDetailsElement).open) {
		expanded.delete(id)
		return
	}
	expanded.add(id)
	if (details.value[id] === undefined || details.value[id] === 'failed') {
		loadMessage(id)
	}
}

const refreshDetails = async (): Promise<void> => {
	const open = items.value.map((item) => item.id).filter((id) => expanded.has(id))
	// The open ones keep what they show until the new version is in.
	details.value = Object.fromEntries(open
		.filter((id) => details.value[id] !== undefined)
		.map((id) => [id, details.value[id]!]))
	await Promise.all(open.map(loadMessage))
}

const detailOf = (id: number): MessageDetail | null => {
	const loaded = details.value[id]
	return loaded === undefined || loaded === 'failed' ? null : loaded
}

const responseText = (item: MessageSummary): string => {
	const loaded = details.value[item.id]
	if (loaded !== undefined && loaded !== 'failed') {
		return messageDetails(loaded.message)
	}
	// The row already has the outcome in words, which for a related email names
	// the booking it matched. Only the response itself has to be fetched.
	return [item.error, loaded === 'failed'
		? t('travelmanager', 'Could not load the model response.')
		: t('travelmanager', 'Loading…')].filter(Boolean).join('\n\n')
}

const listSettled = useListView(messagesWindow, () => ({
	filter: filter.value,
	sort: sort.value,
	direction: direction.value,
}), [filter, sort, direction], refreshDetails)

// The filter is remembered across views, so it can hide the email just opened,
// and its row is the only place its prompt and response are shown. Opening it
// clears the filter, as in BookingsView.
const filterChecked = useOpenedRecord((record) => {
	if (record.type === 'message' && !passesMessageFilter(filter.value, record.data.message)) {
		filter.value = 'all'
	}
})

/**
 * Open the row the route points at, and bring it into view.
 *
 * Arriving here from the calendar's detail panel means the message is the thing
 * being looked at, and the row body is what this view has that the panel does
 * not — the prompt and the raw model response. It would be perverse to land on
 * the list with that still folded away.
 *
 * Nudged imperatively rather than bound with `:open`, so it stays a one-shot: a
 * binding would re-collapse the row the moment anything else re-rendered, and
 * would fight the user every time they closed it themselves.
 *
 * **On arrival only, not on every route change.** Within this view the summary
 * click already toggles the row and the subject click opens the panel — two
 * deliberately separate affordances, and expanding on selection would merge
 * them. App.vue swaps views without keep-alive, so arriving from anywhere else
 * mounts this component afresh and onMounted is exactly "you just got here".
 */
const rows = ref<HTMLElement | null>(null)

const revealRoutedMessage = async (): Promise<void> => {
	const detail = route.value.detail
	if (detail?.type !== 'message') {
		return
	}
	await filterChecked
	// Lets a cleared filter start its load, and then the new rows be drawn.
	await nextTick()
	await listSettled()
	await nextTick()
	// There may still be no such row: the email can be further down than the
	// loaded page. The panel shows it either way.
	const row = rows.value?.querySelector<HTMLDetailsElement>(`details[data-message="${detail.id}"]`)
	if (row === null || row === undefined) {
		return
	}
	row.open = true
	// 'nearest' so a row already on screen does not jump.
	row.scrollIntoView({ block: 'nearest' })
}

onMounted(revealRoutedMessage)

const columnLabels: Record<MessageSort, string> = {
	subject: t('travelmanager', 'Subject'),
	sender: t('travelmanager', 'From'),
	received: t('travelmanager', 'Date received'),
	processed: t('travelmanager', 'Last processed'),
	attempts: t('travelmanager', 'Attempts'),
	status: t('travelmanager', 'Status'),
}

const columns = MESSAGE_COLUMNS.map((column) => ({ key: column.key, label: columnLabels[column.key] }))

const onSortColumn = (column: MessageSort): void => {
	direction.value = nextSortDirection(MESSAGE_COLUMNS, column, sort.value, direction.value)
	sort.value = column
}

const filters: { key: string, label: string }[] = [
	{ key: 'all', label: t('travelmanager', 'All') },
	{ key: 'attention', label: t('travelmanager', 'Needs attention') },
	{ key: 'processed', label: t('travelmanager', 'Extracted') },
	{ key: 'related', label: t('travelmanager', 'Related') },
	{ key: 'no_booking', label: t('travelmanager', 'No booking') },
	{ key: 'waiting', label: t('travelmanager', 'Waiting') },
	// Last, and outside the status run above it: these rows keep whatever status
	// they had. The chip is how you find one again, so that discarding is
	// undoable rather than a one-way trip.
	{ key: 'discarded', label: t('travelmanager', 'Discarded') },
]

const copyText = async (text: string) => {
	try {
		await navigator.clipboard.writeText(text)
		showSuccess(t('travelmanager', 'Copied to clipboard'))
	} catch (e) {
		showError(t('travelmanager', 'Could not copy to clipboard'))
	}
}

// Retained email bodies, keyed by message id and fetched on first expand: the
// list response deliberately omits them, and loading every one up front would
// pull up to 20000 chars per row for text nobody has asked to see.
const rawBodies = ref<Record<number, string>>({})

const rawBody = (id: number): string => rawBodies.value[id] ?? t('travelmanager', 'Loading…')

const onRawMessageToggle = async (id: number, event: Event) => {
	const open = (event.target as HTMLDetailsElement).open
	if (!open || rawBodies.value[id] !== undefined) {
		return
	}
	try {
		const body = await fetchMessageBody(id)
		rawBodies.value[id] = body || t('travelmanager', '(no body retained)')
	} catch (e) {
		// Kept in the box rather than raised as a toast: the failure belongs to
		// this one section, and a toast would leave "Loading…" sitting there.
		rawBodies.value[id] = t('travelmanager', 'Could not load the message body.')
	}
}

// Rows with a request in flight. `retryable` reads the status as loaded, which
// stays `failed` until the reload after the retry lands, so without this a
// second click sent a second retry. The server refuses that one now, but the
// button should not offer it. Discard shares the set: one change at a time per
// row, and a retry clears the discard anyway.
const inFlight = ref<Set<number>>(new Set())

const whileInFlight = async (id: number, work: () => Promise<void>): Promise<void> => {
	if (inFlight.value.has(id)) {
		return
	}
	inFlight.value = new Set(inFlight.value).add(id)
	try {
		await work()
	} finally {
		const rest = new Set(inFlight.value)
		rest.delete(id)
		inFlight.value = rest
	}
}

const onRetry = (id: number) => whileInFlight(id, async () => {
	try {
		await retryMessage(id)
		// The model answers asynchronously, so the row will not settle until a
		// later reload — say so rather than implying it is already done.
		showSuccess(t('travelmanager', 'Extraction re-scheduled — refresh in a moment to see the result'))
		await reload()
	} catch (e) {
		// A refusal says why (another tab already retried it, say), and means
		// the row on screen is out of date.
		const refusal = refusalMessage(e)
		showError(refusal ?? t('travelmanager', 'Could not re-run the extraction'))
		if (refusal !== null) {
			await reload()
		}
	}
})

const onDiscard = (id: number, discarded: boolean) => whileInFlight(id, async () => {
	try {
		await discardMessage(id, discarded)
		// Names where it went, because the row does not move: with the default
		// "All" filter it stays exactly where it was, only quieter, and a toast
		// that said merely "Discarded" would leave the user looking for it.
		showSuccess(discarded
			? t('travelmanager', 'Discarded — it no longer counts as needing attention, and stays under the Discarded filter')
			: t('travelmanager', 'This message counts as needing attention again'))
		await reload()
	} catch (e) {
		showError(t('travelmanager', 'Could not update this message'))
	}
})

// On a phone the navigation is a closed drawer, so Refresh moves here.
const isMobile = useIsMobile()
</script>

<template>
	<div class="tm-content tm-grid-view">
		<div class="tm-toolbar">
			<h2 class="tm-toolbar-heading">
				{{ t('travelmanager', 'Messages') }}
			</h2>
			<GridSortMenu :columns="columns"
				:sort="sort"
				:direction="direction"
				@select="onSortColumn($event as MessageSort)" />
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
		<NcEmptyContent v-if="failed && items.length === 0"
			:name="t('travelmanager', 'Could not load the messages')"
			:description="t('travelmanager', 'Refresh to try again.')" />
		<NcEmptyContent v-else-if="!loading && items.length === 0"
			:name="summary.messages === 0 ? t('travelmanager', 'Nothing ingested yet') : t('travelmanager', 'Nothing matches this filter')"
			:description="summary.messages === 0
				? t('travelmanager', 'Emails read from your travel mailbox will be listed here.')
				: t('travelmanager', 'Try a different filter to see the other messages.')" />

		<div v-if="items.length > 0" :class="['tm-row-summary', 'tm-grid-header', $style.columns]">
			<span aria-hidden="true" />
			<button v-for="column in columns"
				:key="column.key"
				type="button"
				:class="['tm-column-heading', { 'tm-column-heading-active': sort === column.key }]"
				@click="onSortColumn(column.key)">
				<span class="tm-heading-label">{{ column.label }}</span>
				<span class="tm-sort-marker" aria-hidden="true">
					{{ sortMarker(sort, column.key, direction) }}
				</span>
			</button>
		</div>
		<!-- Dropped entirely when empty, not just left without rows: its own
		     top/bottom rules would otherwise collapse into a stray line. -->
		<ol v-if="items.length > 0" ref="rows" class="tm-rows">
			<li v-for="item in items" :key="item.id">
				<details :data-message="item.id"
					:class="['tm-row', {
						'tm-row-selected': isOpen('message', item.id),
						'tm-muted': item.discarded,
					}]"
					@toggle="onRowToggle(item.id, $event)">
					<summary :class="['tm-row-summary', $style.columns]">
						<svg class="tm-chevron"
							viewBox="0 0 24 24"
							width="16"
							height="16"
							aria-hidden="true">
							<path d="M9 5l7 7-7 7"
								fill="none"
								stroke="currentColor"
								stroke-width="2"
								stroke-linecap="round"
								stroke-linejoin="round" />
						</svg>
						<!-- The paperclip says the model was also given an attachment's
						     text — worth knowing when reading what came back. Beside the
						     button, not inside it, so a long subject's ellipsis cannot clip
						     it (as the Bookings grid does with its duplicate mark). Muted,
						     not amber: it is provenance, not a task. -->
						<span class="tm-cell-name">
							<button type="button"
								class="tm-cell-text tm-open-link"
								@click.stop.prevent="openDetail('message', item.id)">
								{{ item.subject || t('travelmanager', '(no subject)') }}
							</button>
							<PaperclipIcon v-if="readAttachments(item).length > 0"
								:class="$style.attachment"
								:size="16"
								:title="t('travelmanager', 'Includes text from a PDF attachment')" />
						</span>
						<span class="tm-cell-text">{{ item.sender }}</span>
						<span class="tm-cell-meta">{{ formatTimestamp(item.sentAt) }}</span>
						<span class="tm-cell-meta">{{ formatTimestamp(item.processedAt) }}</span>
						<span class="tm-cell-meta">{{ item.attempts }}</span>
						<!-- Both axes, as the Bookings grid shows its own two: the status
						     keeps saying what the pipeline observed — that is the diagnosis,
						     and what prompt tuning reads — while Discarded says what the user
						     decided. The amber goes with the decision, because amber means
						     "this wants something from you" and this row no longer does. -->
						<span class="tm-badges tm-cell-status">
							<span :class="['tm-badge', {
								'tm-badge-warning': unresolved(item) && !item.discarded,
							}]">
								{{ messageStatusLabel(item.status) }}
							</span>
							<span v-if="item.discarded" class="tm-badge">
								{{ t('travelmanager', 'Discarded') }}
							</span>
						</span>
					</summary>
					<div class="tm-row-body">
						<!-- No metadata repeated here: the grid row above already carries
						     From/dates/attempts. What the body adds is what does not fit a
						     column — why it failed, and the retry. -->
						<NcNoteCard v-for="(notice, i) in messageNotices(item, detailOf(item.id)?.createdBookings)"
							:key="i"
							class="tm-notice"
							:type="notice.type"
							:text="notice.text" />
						<!-- The two halves of a diagnosis: what we sent the model, and what
						     it sent back. Both start collapsed — the body is fetched only
						     once its section is opened. -->
						<details v-if="item.canRetry"
							:class="$style.section"
							@toggle="onRawMessageToggle(item.id, $event)">
							<summary>{{ t('travelmanager', 'Raw message') }}</summary>
							<div :class="$style.textBox">
								<!-- Wrapper, not the button itself: NcButton's own
								     `position: relative` is the same specificity as ours and its
								     stylesheet loads later, so it would win. -->
								<span :class="$style.copyButton">
									<NcButton variant="secondary" @click="copyText(rawBody(item.id))">
										{{ t('travelmanager', 'Copy') }}
									</NcButton>
								</span>
								<pre :class="$style.text">{{ rawBody(item.id) }}</pre>
							</div>
						</details>
						<!-- Long, so kept out of the way — but opened by default when
						     something went wrong, since that is why you came here. -->
						<details v-if="hasDetails(item)"
							:class="$style.section"
							:open="item.status === 'failed' || item.status === 'dropped' || item.status === 'related'">
							<summary>{{ t('travelmanager', 'Model response') }}</summary>
							<div :class="$style.textBox">
								<span :class="$style.copyButton">
									<NcButton variant="secondary"
										:disabled="detailOf(item.id) === null"
										@click="copyText(responseText(item))">
										{{ t('travelmanager', 'Copy') }}
									</NcButton>
								</span>
								<pre :class="$style.text">{{ responseText(item) }}</pre>
							</div>
						</details>
						<div class="tm-actions">
							<!-- Shown whenever a retry is possible in principle, disabled while
							     one is in flight: a control that vanishes is more confusing
							     than one that greys out with a reason. -->
							<NcButton v-if="item.canRetry"
								variant="secondary"
								:disabled="!retryable(item) || inFlight.has(item.id)"
								@click="onRetry(item.id)">
								{{ t('travelmanager', 'Retry extraction') }}
							</NcButton>
							<!-- The other answer to a failure, for the rows a retry cannot
							     fix: an email genuinely about travel that carries nothing a
							     booking needs will be refused again however often it is
							     re-run. Discard/Restore rather than a word of its own — a
							     booking already uses both for the same idea, and discarding
							     is soft there too. Offered only where it does something — a
							     row that never asked for attention has nothing to discard —
							     but it must stay offered *after* the click, or the control
							     that undoes the action would vanish with the action. Hence
							     `unresolved`, which is about the status alone. -->
							<NcButton v-if="unresolved(item)"
								variant="secondary"
								:disabled="inFlight.has(item.id)"
								@click="onDiscard(item.id, !item.discarded)">
								{{ item.discarded
									? t('travelmanager', 'Restore')
									: t('travelmanager', 'Discard') }}
							</NcButton>
							<span v-if="!item.canRetry" class="tm-meta">
								{{ item.failureKind === 'no_text' || item.failureKind === 'read'
									? t('travelmanager', 'There was no email text to send, so this cannot be re-run.')
									: t('travelmanager', 'The email text is no longer retained, so this cannot be re-run.') }}
							</span>
						</div>
					</div>
				</details>
			</li>
		</ol>
		<ListFooter :list="messagesWindow" />
	</div>
</template>

<style module>
.attachment {
	flex-shrink: 0;
	color: var(--color-text-maxcontrast);
}

/* Subject and From share the flexible space 3:2 — the subject is the longer
   string and the one you read; the sender only needs to be recognisable. */
.columns {
	grid-template-columns: 16px minmax(0, 3fr) minmax(0, 2fr) 180px 180px 80px 200px;
}

/* Columns drop as space runs out, least-scanned first. The expanded row body no
   longer repeats this metadata, so a dropped column is genuinely not shown at
   that width — only Attempts survives, inside the Model response text.
   Steps follow the space the grid has, not the window — see the note in
   BookingsView. Exclusive ranges, doubled class, same reasons. */
@container tm-grid (780px <= width < 1100px) {
	.columns.columns {
		grid-template-columns: 16px minmax(0, 3fr) minmax(0, 2fr) 180px 200px;
	}

	/* Last processed, Attempts. */
	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(6) {
		display: none;
	}
}

@container tm-grid (600px <= width < 780px) {
	.columns.columns {
		grid-template-columns: 16px minmax(0, 1fr) auto;
	}

	/* From, Date received — the subject and the status are what you scan for.
	   Last processed and Attempts, as in the step above. */
	.columns.columns > *:nth-child(3),
	.columns.columns > *:nth-child(4),
	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(6) {
		display: none;
	}
}

/* Compact: a two-line card — subject and status, then sender and when it
   arrived. The chevron keeps its own column so the row still reads as
   something that opens.
   Two auto columns, not one: the end of each line spans what the other line's
   end leaves, so the status and the (much wider) timestamp each take only
   their own width. With one shared column the subject gave up the timestamp's
   ~140px as well, leaving it ~120px on a 360px phone. 600px: keep in step with the compact block in grid.css. */
@container tm-grid (width < 600px) {
	.columns.columns {
		grid-template-columns: 16px minmax(0, 1fr) auto auto;
		grid-template-areas:
			'chev subject subject  status'
			'.    sender  received received';
	}

	.columns.columns > *:nth-child(1) { grid-area: chev; }
	.columns.columns > *:nth-child(2) { grid-area: subject; }
	.columns.columns > *:nth-child(3) { grid-area: sender; }

	.columns.columns > *:nth-child(4) {
		grid-area: received;
		justify-self: end;
	}

	.columns.columns > *:nth-child(7) {
		grid-area: status;
		justify-self: end;
	}

	.columns.columns > *:nth-child(5),
	.columns.columns > *:nth-child(6) {
		display: none;
	}
}

.section {
	margin: 8px 0 0;
	font-size: 0.9em;
}

/* Positioning context for the copy button, which floats over the text rather
   than sitting above it — one less row of chrome between you and the content. */
.textBox {
	position: relative;
}

/* Pinned to the box, not the text, so it stays put while the content scrolls
   under it. Inset clears the pre's own scrollbar. */
.copyButton {
	position: absolute;
	inset-block-start: 12px;
	inset-inline-end: 16px;
	z-index: 1;
}

.text {
	margin: 8px 0 0;
	padding: 8px;
	/* Room at the end of the first line so the button never lands on text. */
	padding-inline-end: 72px;
	max-height: 300px;
	overflow: auto;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	background-color: var(--color-background-dark);
	border-radius: var(--border-radius);
}
</style>
