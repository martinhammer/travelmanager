<script setup lang="ts">
import { computed, ref } from 'vue'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import type { BookingBase, BookingUpdate, ReviewState } from './api'
import { applyUpdate, leaveDuplicateGroup, rejectUpdate, setBookingReviewState, undoUpdate } from './api'
import type { DetailType, Named } from './detail'
import BookingDetails from './BookingDetails.vue'
import UpdateCard from './UpdateCard.vue'
import { refusalMessage } from './backup'
import { detailLabel } from './detail'
import { bookingSpan, reviewActions } from './bookings'
import {
	askDeleteBooking,
	askDeleteTrip,
	openLinkDialog,
	openTripEditor,
	openTripPicker,
} from './dialogs'
import {
	attachmentOutcomeLabel,
	bookingLabel,
	bookingStatusLabel,
	actionLabel,
	relatedUpdateLabel,
	reviewLabels,
	reviewStateLabel,
	tripLabel,
	tripTypeLabel,
	typeName,
	updateStateLabel,
} from './labels'
import { formatDay, formatSpan, formatTimestamp } from './grid'
import { detail, loadDetail, reload, reportFailure } from './store'
import { messageStatusLabel } from './messages'
import { openedFromMessage } from './navigation'

/**
 * The one place a booking, trip or message is shown in full — openable from any
 * view, and later from the calendar. Its job beyond display is the *trail*: every
 * panel names the things it is connected to and offers to open them, so you can
 * always get from a booking back to the email that produced it.
 *
 * It is also where a booking or a trip is *acted on*. Bookings and Trips rows no
 * longer expand: the row body was a poorer copy of this panel, and duplicating it
 * meant two places to keep a field in step — and the one that most users saw had
 * no cross-links at all, which is exactly the trail this panel exists to keep.
 * (Messages rows still expand; their body is a wide diagnostic pane, not a second
 * copy of the card, and a 20k-character model response is unreadable in here.)
 */
const props = defineProps<{
	type: DetailType
	id: number
	/** Label of wherever this was opened from, for the back button. */
	backLabel: string | null
}>()

const emit = defineEmits<{
	close: []
	back: []
	/** Follow a link; `from` names the record it was followed from. */
	open: [type: DetailType, id: number, from: string | null]
}>()

// App.vue keys this component by record, so setup runs once for each.
reportFailure(loadDetail(props.type, props.id))

// The store may still hold the previous panel's record.
const state = computed(() =>
	detail.value?.type === props.type && detail.value.id === props.id ? detail.value : null)
const status = computed(() => state.value?.status ?? 'loading')

const ofBooking = computed(() => state.value?.record?.type === 'booking' ? state.value.record.data : null)
const ofTrip = computed(() => state.value?.record?.type === 'trip' ? state.value.record.data : null)
const ofMessage = computed(() => state.value?.record?.type === 'message' ? state.value.record.data : null)

const booking = computed(() => ofBooking.value?.booking ?? null)
const trip = computed(() => ofTrip.value?.trip ?? null)
const message = computed(() => ofMessage.value?.message ?? null)

/** The record in the form that names it, once loaded. */
const named = computed((): Named | null => {
	if (booking.value !== null) {
		return { type: 'booking', item: booking.value }
	}
	if (trip.value !== null) {
		return { type: 'trip', item: trip.value }
	}
	return message.value === null ? null : { type: 'message', item: message.value }
})

const follow = (type: DetailType, id: number): void =>
	emit('open', type, id, named.value === null ? null : detailLabel(named.value))

/** The colour to mark the panel heading with, if this is a trip that has one. */
const headerColor = computed(() => trip.value?.color ?? null)

const title = computed(() => {
	// Through the label helpers, so a stray HTML entity in an extracted title
	// reads as its character here exactly as it does in the grid.
	if (booking.value !== null) {
		return bookingLabel(booking.value)
	}
	if (trip.value !== null) {
		return tripLabel(trip.value)
	}
	if (message.value !== null) {
		return message.value.subject || t('travelmanager', '(no subject)')
	}
	switch (status.value) {
	case 'missing':
		return t('travelmanager', 'Not found')
	case 'failed':
		return t('travelmanager', 'Could not be loaded')
	default:
		return t('travelmanager', 'Loading…')
	}
})

/** A label/value pair, dropped when the value is empty. */
interface Field { label: string, value: string }

const field = (label: string, value: string | number | null | undefined): Field | null =>
	value === null || value === undefined || value === '' ? null : { label, value: String(value) }

/**
 * The entity's own attributes, shown the same way as its detail fields.
 *
 * The panel has no grid row above it, so it carries everything a column would —
 * squeezing them onto one subtitle line under the title made them unreadable and
 * inconsistent with the label/value pairs immediately below.
 */
const headerFields = computed<Field[]>(() => {
	const item = booking.value
	if (item !== null) {
		return [
			field(t('travelmanager', 'Type'), typeName(item.type)),
			field(t('travelmanager', 'Status'), [
				reviewStateLabel(item.reviewState),
				// Only when it isn't the plain case: the two axes are orthogonal.
				item.status === 'active' ? null : bookingStatusLabel(item.status),
			].filter(Boolean).join(' · ')),
			field(item.type === 'car_rental'
				? t('travelmanager', 'Supplier')
				: t('travelmanager', 'Provider'), item.provider),
			field(t('travelmanager', 'Booking reference'), item.bookingReference),
			field(t('travelmanager', 'Confirmation number'), item.confirmationNumber),
			field(t('travelmanager', 'Travel dates'), bookingSpan(item)),
		].filter((f): f is Field => f !== null)
	}
	if (trip.value !== null) {
		return [
			// Empty for an unclassified trip, and `field` drops empties — so the row
			// is absent rather than saying "Type: —".
			field(t('travelmanager', 'Type'), tripTypeLabel(trip.value.type)),
			field(t('travelmanager', 'Travel dates'), formatSpan(trip.value.spanStart, trip.value.spanEnd)),
			field(t('travelmanager', 'Bookings'), trip.value.bookingCount),
		].filter((f): f is Field => f !== null)
	}
	if (message.value !== null) {
		return [
			field(t('travelmanager', 'From'), message.value.sender),
			field(t('travelmanager', 'Status'), message.value.status === 'unmatched'
				? t('travelmanager', 'Update rejected · Booking not found')
				: messageStatusLabel(message.value.status)),
			field(t('travelmanager', 'Received'), formatTimestamp(message.value.sentAt)),
			field(t('travelmanager', 'Last processed'), formatTimestamp(message.value.processedAt)),
			field(t('travelmanager', 'Attempts'), message.value.attempts),
		].filter((f): f is Field => f !== null)
	}
	return []
})

// --- the trail ------------------------------------------------------------

const bookingTrip = computed(() => ofBooking.value?.trip ?? null)
const bookingMessage = computed(() => ofBooking.value?.sourceMessage ?? null)
const bookingUpdates = computed(() => ofBooking.value?.updates ?? [])
const pendingUpdates = computed(() => bookingUpdates.value.filter((update) => update.state === 'pending'))
const tripBookings = computed(() => ofTrip.value?.bookings ?? [])
const messageBookings = computed(() => ofMessage.value?.createdBookings ?? [])

// The 'related' case: bookings this email is about but did not create. Kept
// separate from the list above — "made this" and "is about this" are different
// claims, and conflating them would misreport what the app actually did.
const messageRelated = computed(() => ofMessage.value?.relatedBookings ?? [])
const updateFor = (bookingId: number): BookingUpdate | undefined =>
	ofMessage.value?.updates.find((update) => update.bookingId === bookingId)

// A third, different claim again: not "this email is about that booking" but
// "these two bookings may be the same thing". It hangs off the bookings rather
// than the message, so it shows on both sides of the pair and on either email
// that produced one of them — which of the two arrived first is an accident of
// processing order that the user should not have to reason about.
const bookingDuplicates = computed(() => ofBooking.value?.duplicates ?? [])
const messageDuplicates = computed(() => ofMessage.value?.duplicates ?? [])

// --- acting on it ----------------------------------------------------------

// A request from this panel is in flight. The buttons only change once the
// reload after it lands, so until then a second click repeated the same
// transition: a second toast, a second write.
const acting = ref(false)

/**
 * Say the booking in this row is not the same as the rest of the group. Acts on
 * the row, not on the card: with three bookings grouped, "not a duplicate" has
 * to name which one, and the row is the only place that answer is unambiguous.
 * The others stay grouped.
 * @param item the booking listed in the row the button was pressed in
 */
const onNotADuplicate = async (item: BookingBase) => {
	if (acting.value) {
		return
	}
	acting.value = true
	try {
		await leaveDuplicateGroup(item.id)
		showSuccess(t('travelmanager', 'Marked as a different booking'))
		await reload()
	} catch (e) {
		showError(t('travelmanager', 'Could not update the booking'))
	} finally {
		acting.value = false
	}
}

/**
 * Decide on an update, or take the decision back. Whatever the answer, the booking
 * is read again: a refusal means it is no longer what the card shows.
 * @param request the request to make
 * @param done what to say when it succeeds
 */
const onUpdate = async (request: () => Promise<void>, done: string) => {
	if (acting.value) {
		return
	}
	acting.value = true
	try {
		await request()
		showSuccess(done)
	} catch (e) {
		showError(refusalMessage(e) ?? t('travelmanager', 'Could not update the booking'))
	}
	try {
		await reload()
	} finally {
		acting.value = false
	}
}

const onApply = (update: BookingUpdate) => onUpdate(
	() => applyUpdate(update.id, update.plan?.token ?? ''),
	t('travelmanager', 'Update applied'),
)
const onReject = (update: BookingUpdate) => onUpdate(
	() => rejectUpdate(update.id),
	t('travelmanager', 'Update rejected'),
)
const onUndo = (update: BookingUpdate) => onUpdate(
	() => undoUpdate(update.id),
	t('travelmanager', 'Update undone. It is waiting for you again'),
)

/**
 * @param item the booking being moved
 * @param target the review state to move it to
 */
const onReview = async (item: BookingBase, target: ReviewState) => {
	// Discarding unlinks the booking from its trip, and Restore does not put it
	// back. Say so at the moment it happens rather than letting the user find the
	// trip empty later.
	const unfiled = target === 'discarded' && item.tripId !== null
	if (acting.value) {
		return
	}
	acting.value = true
	try {
		await setBookingReviewState(item.id, target)
		showSuccess(unfiled
			? t('travelmanager', 'Booking discarded and removed from its trip')
			: reviewLabels[target].done)
		await reload()
	} catch (e) {
		showError(t('travelmanager', 'Could not update the booking'))
	} finally {
		acting.value = false
	}
}

/**
 * Confirming a *draft* asks which trip it belongs to first; every other review
 * transition applies straight away. Restoring an archived booking also targets
 * 'confirmed', but it is an undo rather than a first decision and it keeps the
 * trip it already had — hence the reviewState check rather than a target check
 * alone.
 * @param item the booking being acted on
 * @param target the review state the button moves it to
 */
const onReviewAction = (item: BookingBase, target: ReviewState) => {
	if (target === 'confirmed' && item.reviewState === 'draft') {
		openTripPicker(item)
		return
	}
	onReview(item, target)
}

/**
 * Archiving and discarding are never the obvious next thing to do, so they never
 * take the primary slot; confirming and restoring are. Discarding is the one
 * that throws work away — it is reversible, so not a destructive *confirmation*,
 * but it still warrants the warning colour rather than sitting quietly beside
 * Archive.
 * @param target the review state the button moves the booking to
 */
const reviewVariant = (target: ReviewState): 'primary' | 'secondary' | 'error' => {
	if (target === 'discarded') {
		return 'error'
	}
	return target === 'archived' ? 'secondary' : 'primary'
}
</script>

<template>
	<!-- The trip's colour rides on the heading rather than sitting in a field of
	     its own: it identifies the trip, exactly as it does in front of the name
	     on both grids, and "Colour: #bf678b" is a hex nobody needs to read. Drawn
	     with a ::before on Nextcloud's own heading row (see .tm-sidebar-swatch in
	     grid.css) because the panel takes its name as a string. -->
	<NcAppSidebar :name="title"
		:class="['tm-sidebar', { 'tm-sidebar-swatch': headerColor !== null }]"
		:style="{ '--tm-sidebar-swatch': headerColor ?? undefined }"
		@update:open="emit('close')">
		<!-- The sidebar's slot runs flush to its edge; the title above it is
		     inset. Half that inset keeps the text and lozenges off the border
		     without pretending to line up with the heading. -->
		<div :class="$style.body">
			<!-- The trail back, when this was opened from somewhere else. Uses the
			     browser's own history, so it stays in step with the Back button. -->
			<NcButton v-if="backLabel !== null"
				:class="$style.back"
				variant="tertiary"
				@click="emit('back')">
				← {{ backLabel }}
			</NcButton>

			<NcEmptyContent v-if="status === 'loading'" :name="t('travelmanager', 'Loading…')">
				<template #icon>
					<NcLoadingIcon />
				</template>
			</NcEmptyContent>
			<NcEmptyContent v-else-if="status === 'failed'"
				:name="t('travelmanager', 'Could not be loaded')"
				:description="t('travelmanager', 'Refresh to try again.')" />
			<NcEmptyContent v-else-if="status === 'missing'"
				:name="t('travelmanager', 'Not found')"
				:description="t('travelmanager', 'This item no longer exists, or was deleted.')" />

			<!-- First, above the fields it would change. -->
			<UpdateCard v-if="booking !== null && pendingUpdates.length > 0"
				:booking="booking"
				:updates="pendingUpdates"
				:message-id="openedFromMessage"
				:busy="acting"
				@apply="onApply"
				@reject="onReject"
				@open-message="follow('message', $event)" />

			<!-- The entity's own attributes and its type-specific fields in one
			     grid, so a single label column serves the whole panel — see
			     .tm-fields-group in grid.css. -->
			<div v-if="status === 'ready'" class="tm-fields-group">
				<template v-for="entry in headerFields" :key="entry.label">
					<span class="tm-field-label">{{ entry.label }}</span>
					<span class="tm-field-value">{{ entry.value }}</span>
				</template>
				<BookingDetails v-if="booking !== null" :booking="booking" />
			</div>

			<template v-if="booking !== null">
				<h4 :class="$style.heading">
					{{ t('travelmanager', 'Related') }}
				</h4>
				<ul :class="$style.links">
					<!-- Lozenge then link, as in the booking lists: the lozenge says what
					     kind of thing this is, the link says which one. -->
					<li v-if="bookingTrip !== null" :class="$style.linkRow">
						<span class="tm-badge">{{ t('travelmanager', 'Trip') }}</span>
						<NcButton :class="$style.link" variant="tertiary" @click="follow('trip', bookingTrip.id)">
							{{ tripLabel(bookingTrip) }}
						</NcButton>
					</li>
					<li v-if="bookingMessage !== null" :class="$style.linkRow">
						<span class="tm-badge">{{ t('travelmanager', 'Message') }}</span>
						<NcButton :class="$style.link" variant="tertiary" @click="follow('message', bookingMessage.id)">
							<span :class="$style.twoLines">
								<span :class="$style.firstLine">{{ bookingMessage.subject || bookingMessage.messageId }}</span>
								<span :class="$style.meta">{{ formatDay(bookingMessage.sentAt) }}</span>
							</span>
						</NcButton>
					</li>
					<!-- What later emails said, in place of a history of its own. -->
					<li v-for="update in bookingUpdates" :key="update.id" :class="$style.linkRow">
						<span :class="['tm-badge', { 'tm-badge-warning': update.state === 'pending' }]">
							{{ t('travelmanager', 'Update') }}
						</span>
						<NcButton :class="[$style.link, $style.linkRowGrow]"
							variant="tertiary"
							:disabled="update.message === null"
							@click="update.message !== null && follow('message', update.message.id)">
							<span :class="$style.twoLines">
								<span :class="$style.firstLine">{{ update.message?.subject || t('travelmanager', '(no subject)') }}</span>
								<span :class="$style.meta">{{ formatDay(update.sentAt) }} · {{ updateStateLabel(update) }}</span>
							</span>
						</NcButton>
						<NcButton v-if="update.canUndo" :disabled="acting" @click="onUndo(update)">
							{{ t('travelmanager', 'Undo') }}
						</NcButton>
					</li>
					<li v-if="bookingTrip === null && bookingMessage === null && bookingUpdates.length === 0" :class="$style.none">
						{{ t('travelmanager', 'Nothing linked to this booking yet.') }}
					</li>
				</ul>

				<!-- Its own section, not a row under "Related": this is the one
				     link that asks the user a question rather than just offering a
				     way across — so the answer lives here too, per row, rather
				     than in Actions where it read as another way to say "keep". -->
				<template v-if="bookingDuplicates.length > 0">
					<h4 :class="$style.heading">
						{{ n('travelmanager', 'Potential duplicate', 'Potential duplicates', bookingDuplicates.length) }}
					</h4>
					<p :class="$style.hint">
						{{ n('travelmanager',
							'This booking and the one below may be the same one, read from different emails. Open it to compare, then discard whichever is wrong.',
							'This booking and the {n} below may all be the same one, read from different emails. Open them to compare, then discard whichever are wrong.',
							bookingDuplicates.length, { n: bookingDuplicates.length }) }}
					</p>
					<ul :class="$style.links">
						<li v-for="item in bookingDuplicates" :key="item.id" :class="$style.linkRow">
							<span class="tm-badge">{{ typeName(item.type) }}</span>
							<NcButton :class="[$style.link, $style.linkRowGrow]" variant="tertiary" @click="follow('booking', item.id)">
								{{ bookingLabel(item) }}
							</NcButton>
							<!-- Removes *this row's* booking from the group, leaving
							     any others grouped: one of three being different
							     settles nothing about the other two. -->
							<NcButton variant="tertiary" :disabled="acting" @click="onNotADuplicate(item)">
								{{ t('travelmanager', 'Not a duplicate') }}
							</NcButton>
						</li>
					</ul>
				</template>

				<h4 :class="$style.heading">
					{{ t('travelmanager', 'Actions') }}
				</h4>
				<div class="tm-actions">
					<!-- Primary while the booking has no trip — filing it is then the
					     one thing still outstanding; secondary once it has one, where
					     the button is a way back in rather than a task. -->
					<NcButton v-if="booking.reviewState === 'confirmed'"
						:variant="booking.tripId === null ? 'primary' : 'secondary'"
						@click="openTripPicker(booking)">
						{{ t('travelmanager', 'Trip') }}
					</NcButton>
					<NcButton v-for="target in reviewActions(booking)"
						:key="target"
						:variant="reviewVariant(target)"
						:disabled="acting"
						@click="onReviewAction(booking, target)">
						{{ actionLabel(booking, target) }}
					</NcButton>
					<NcButton v-if="booking.reviewState === 'discarded' || booking.reviewState === 'archived'"
						variant="error"
						@click="askDeleteBooking(booking)">
						{{ t('travelmanager', 'Delete permanently') }}
					</NcButton>
				</div>
			</template>

			<template v-else-if="trip !== null">
				<h4 :class="$style.heading">
					{{ t('travelmanager', 'Bookings') }}
				</h4>
				<ul :class="$style.links">
					<li v-for="item in tripBookings" :key="item.id" :class="$style.linkRow">
						<span class="tm-badge">{{ typeName(item.type) }}</span>
						<NcButton :class="$style.link" variant="tertiary" @click="follow('booking', item.id)">
							{{ bookingLabel(item) }}
						</NcButton>
					</li>
					<li v-if="tripBookings.length === 0" :class="$style.none">
						{{ t('travelmanager', 'No bookings linked to this trip yet.') }}
					</li>
				</ul>

				<h4 :class="$style.heading">
					{{ t('travelmanager', 'Actions') }}
				</h4>
				<div class="tm-actions">
					<NcButton variant="secondary" @click="openTripEditor(trip)">
						{{ t('travelmanager', 'Edit') }}
					</NcButton>
					<NcButton variant="secondary" @click="openLinkDialog(trip)">
						{{ t('travelmanager', 'Bookings') }}
					</NcButton>
					<NcButton variant="error" @click="askDeleteTrip(trip)">
						{{ t('travelmanager', 'Delete') }}
					</NcButton>
				</div>
			</template>

			<template v-else-if="message !== null">
				<!-- What the email contained beyond its body, before what came of
				     it. The files themselves are not kept, so these are names, not
				     links; the expanded Messages row says why any was not read. -->
				<template v-if="message.attachments.length > 0">
					<h4 :class="$style.heading">
						{{ t('travelmanager', 'PDF attachments') }}
					</h4>
					<ul :class="$style.links">
						<li v-for="(attachment, i) in message.attachments" :key="i" :class="$style.linkRow">
							<span :class="['tm-badge', { 'tm-badge-warning': attachment.outcome !== 'read' && attachment.outcome !== 'disabled' }]">
								{{ attachmentOutcomeLabel(attachment.outcome) }}
							</span>
							<span>{{ attachment.filename ?? t('travelmanager', 'Unnamed PDF') }}</span>
						</li>
					</ul>
				</template>

				<h4 :class="$style.heading">
					{{ t('travelmanager', 'Bookings from this email') }}
				</h4>
				<ul :class="$style.links">
					<li v-for="item in messageBookings" :key="item.id" :class="$style.linkRow">
						<span class="tm-badge">{{ typeName(item.type) }}</span>
						<NcButton :class="$style.link" variant="tertiary" @click="follow('booking', item.id)">
							{{ bookingLabel(item) }}
						</NcButton>
					</li>
					<li v-if="messageBookings.length === 0" :class="$style.none">
						{{ t('travelmanager', 'This email did not create a booking.') }}
					</li>
				</ul>

				<!-- Bookings this email is about but did not create: either the
				     'related' status, where an earlier email already made the
				     booking, or one the email's own booking may duplicate. -->
				<template v-if="messageRelated.length > 0">
					<h4 :class="$style.heading">
						{{ t('travelmanager', 'Relates to') }}
					</h4>
					<ul :class="$style.links">
						<li v-for="item in messageRelated" :key="item.id" :class="$style.linkRow">
							<span class="tm-badge">{{ typeName(item.type) }}</span>
							<NcButton :class="$style.link" variant="tertiary" @click="follow('booking', item.id)">
								<span :class="$style.twoLines">
									<span :class="$style.firstLine">{{ bookingLabel(item) }}</span>
									<span v-if="updateFor(item.id) !== undefined" :class="$style.meta">
										{{ relatedUpdateLabel(updateFor(item.id)!) }}
									</span>
								</span>
							</NcButton>
						</li>
					</ul>
				</template>

				<!-- Shown on *both* emails of a pair, since it hangs off their
				     bookings rather than off this row. The email that arrived
				     second is not the only one worth looking at. -->
				<template v-if="messageDuplicates.length > 0">
					<h4 :class="$style.heading">
						{{ n('travelmanager', 'Potential duplicate', 'Potential duplicates', messageDuplicates.length) }}
					</h4>
					<ul :class="$style.links">
						<li v-for="item in messageDuplicates" :key="item.id" :class="$style.linkRow">
							<span class="tm-badge">{{ typeName(item.type) }}</span>
							<NcButton :class="$style.link" variant="tertiary" @click="follow('booking', item.id)">
								{{ bookingLabel(item) }}
							</NcButton>
						</li>
					</ul>
				</template>
			</template>
		</div>
	</NcAppSidebar>
</template>

<style module>
.body {
	padding-inline-start: 10px;

	/* The panel scrolls itself (`.app-sidebar` is overflow-y: auto), and a scroll
	   container's last child otherwise ends flush against the bottom edge — which
	   is where the Actions buttons sit. The calendar made this visible: the app
	   content used to scroll the page, so the sidebar rarely scrolled on its own. */
	padding-block-end: 16px;
}

.back {
	margin-bottom: 12px;
}

.heading {
	font-size: 1em;
	color: var(--color-text-maxcontrast);
	margin: 20px 0 4px;
}

.links {
	list-style: none;
	margin: 0;
	padding: 0;
}

/* Lozenge then link. The lozenge and any trailing button never shrink — the
   link is the thing with room to give, and NcButton ellipsises its own text
   once it is allowed to. */
.linkRow {
	display: flex;
	align-items: center;
	gap: 8px;
	min-width: 0;
}

.linkRow > * {
	flex-shrink: 0;
}

.linkRow > .link {
	flex-shrink: 1;
	min-width: 0;
}

/* Where something follows the link (the per-row "Not a duplicate" answer), the
   link takes the slack so that answer sits at the row's end. */
.linkRow > .linkRowGrow {
	flex: 1;
}

/* A link with a second, quieter line: an email's date, or what became of its update. */
.twoLines {
	display: block;
	min-width: 0;
	text-align: start;
	line-height: 1.3;
}

.firstLine,
.meta {
	display: block;
	overflow: hidden;
	text-overflow: ellipsis;
}

.meta {
	font-size: 0.85em;
	font-weight: normal;
	color: var(--color-text-maxcontrast);
}

.none {
	color: var(--color-text-maxcontrast);
}

/* Sits between a heading and the links it explains, so it takes the heading's
   bottom margin rather than adding its own above. */
.hint {
	color: var(--color-text-maxcontrast);
	margin: 0 0 8px;
}

</style>
