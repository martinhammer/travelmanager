<script setup lang="ts">
import { ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import type { BookingListParams, BookingSummary, TripType } from './api'
import { assignBookingToTrip, createTrip, deleteBooking, deleteTrip, listBookings, updateTrip } from './api'
import ListFooter from './ListFooter.vue'
import TripPickerDialog from './TripPickerDialog.vue'
import { bookingListParams, decodeHtmlEntities } from './bookings'
import { refusalMessage } from './backup'
import {
	deleteBookingOpen,
	deleteBookingTarget,
	deleteTripOpen,
	deleteTripTarget,
	linkOpen,
	linkTarget,
	tripEditorOpen,
	tripEditorTarget,
	tripPickerOpen,
	tripPickerTarget,
} from './dialogs'
import { bookingLabel, bookingMeta, tripLabel, tripTypeLabel } from './labels'
import { TRIP_TYPES } from './trips'
import { closeDetail, isOpen } from './navigation'
import { createListWindow } from './listWindow'
import { reload, reportFailure } from './store'

/**
 * Every dialog in the app, rendered once by the shell.
 *
 * They live here rather than in a view because the detail panel raises most of
 * them and the Trips toolbar raises one, so no view owns them any more. What is
 * open lives in `dialogs.ts`; this component is the markup plus what the confirm
 * buttons do.
 */

// Each confirm button is disabled from the click until its request returns.
// Without that a second click sent a second request: two deletes ended in
// "Could not delete" (the row was already gone) right after the success toast,
// and two creates — Enter and the button, or a double click — made two trips.

// --- booking: permanent deletion ------------------------------------------

const deletingBooking = ref(false)

const confirmDeleteBooking = async () => {
	const target = deleteBookingTarget.value
	if (target === null || deletingBooking.value) {
		return
	}
	deletingBooking.value = true
	try {
		await deleteBooking(target.id)
		showSuccess(t('travelmanager', 'Booking deleted'))
		deleteBookingOpen.value = false
		// The panel would otherwise sit there showing "Not found".
		if (isOpen('booking', target.id)) {
			closeDetail()
		}
		deleteBookingTarget.value = null
		await reload()
	} catch (e) {
		showError(t('travelmanager', 'Could not delete the booking'))
	} finally {
		deletingBooking.value = false
	}
}

// --- trip: create / rename -------------------------------------------------

const editName = ref('')

// Seeded when the dialog opens, not on every target change, so typing is never
// overwritten. Decoded so a leftover entity (see decodeHtmlEntities) is cleaned
// up on save.
// '' rather than null for both: NcRadioGroup and NcColorPicker model strings,
// and '' is also what the API reads as "clear it", so nothing has to translate
// between the form's empty and the wire's empty.
const editType = ref<TripType | ''>('')
const editColor = ref('')

watch(tripEditorOpen, (open) => {
	if (open) {
		const target = tripEditorTarget.value
		editName.value = target === null ? '' : decodeHtmlEntities(target.name)
		editType.value = target?.type ?? ''
		editColor.value = target?.color ?? ''
	}
})

const typeOptions = TRIP_TYPES.map((type) => ({ type, label: tripTypeLabel(type) }))

const savingTrip = ref(false)

const submitTrip = async () => {
	const name = editName.value.trim()
	if (!name || savingTrip.value) {
		return
	}
	savingTrip.value = true
	try {
		// Sent on every save, including empty, so clearing a type or colour is a
		// change like any other rather than something the form cannot express.
		const fields = { type: editType.value, color: editColor.value }
		if (tripEditorTarget.value !== null) {
			await updateTrip(tripEditorTarget.value.id, { name, ...fields })
		} else {
			await createTrip(name, fields)
		}
		tripEditorOpen.value = false
		tripEditorTarget.value = null
		await reload()
	} catch (e) {
		// A 400 says what is wrong (an unknown type, a name that is too long).
		showError(refusalMessage(e) ?? (tripEditorTarget.value !== null
			? t('travelmanager', 'Could not update trip')
			: t('travelmanager', 'Could not create trip')))
	} finally {
		savingTrip.value = false
	}
}

// --- trip: linking ---------------------------------------------------------

// The trip's own bookings, listed so they can be taken out again, and the
// confirmed ones that belong to no trip. Only a confirmed booking can be linked:
// a trip groups travel the user has decided is real.
const linkWindow = createListWindow<BookingSummary, BookingListParams>(listBookings)
const { items: linkCandidates, loading: linkLoading } = linkWindow

watch(linkOpen, (open) => {
	if (open && linkTarget.value !== null) {
		// Not the rows of whichever trip was open last.
		linkCandidates.value = []
		reportFailure(linkWindow.loadFirst(bookingListParams({
			trip: `link:${linkTarget.value.id}`,
			sort: 'travel',
			direction: 'smart',
		})))
	}
})

const reloadWithLinks = async (): Promise<void> => {
	await Promise.all([reload(), reportFailure(linkWindow.refreshWindow())])
}

const onLink = async (bookingId: number) => {
	if (linkTarget.value === null) {
		return
	}
	try {
		await assignBookingToTrip(bookingId, linkTarget.value.id)
		await reloadWithLinks()
	} catch (e) {
		showError(t('travelmanager', 'Could not link the booking'))
	}
}

const onUnlink = async (bookingId: number) => {
	try {
		await assignBookingToTrip(bookingId, null)
		await reloadWithLinks()
	} catch (e) {
		showError(t('travelmanager', 'Could not unlink the booking'))
	}
}

// --- trip: deletion --------------------------------------------------------

const deletingTrip = ref(false)

const confirmDeleteTrip = async () => {
	const target = deleteTripTarget.value
	if (target === null || deletingTrip.value) {
		return
	}
	deletingTrip.value = true
	try {
		await deleteTrip(target.id)
		showSuccess(t('travelmanager', 'Trip deleted'))
		deleteTripOpen.value = false
		if (isOpen('trip', target.id)) {
			closeDetail()
		}
		deleteTripTarget.value = null
		await reload()
	} catch (e) {
		showError(t('travelmanager', 'Could not delete the trip'))
	} finally {
		deletingTrip.value = false
	}
}
</script>

<template>
	<div>
		<TripPickerDialog v-model:open="tripPickerOpen" :booking="tripPickerTarget" />

		<NcDialog v-model:open="deleteBookingOpen"
			:name="t('travelmanager', 'Delete booking permanently?')"
			size="small">
			{{ t('travelmanager', 'This removes the booking for good. Because no trace is kept, a later email about the same booking will bring it back as a new draft — discarding instead keeps it out of your way permanently. This cannot be undone.') }}
			<template #actions>
				<NcButton variant="secondary" @click="deleteBookingOpen = false">
					{{ t('travelmanager', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" :disabled="deletingBooking" @click="confirmDeleteBooking">
					{{ t('travelmanager', 'Delete permanently') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog v-model:open="tripEditorOpen"
			:name="tripEditorTarget ? t('travelmanager', 'Edit trip') : t('travelmanager', 'New trip')"
			size="small">
			<NcTextField v-model="editName"
				:label="t('travelmanager', 'Trip name')"
				@keydown.enter="submitTrip" />

			<!-- Plain radios in a row rather than Nextcloud's button variant: with
			     nothing chosen yet — which is every unclassified trip — a pair of
			     segmented buttons reads as two actions, giving no sign that one of
			     them is meant to be picked. The circles say so even when empty.
			     Same shape as the trip picker's list, one line instead of many. -->
			<fieldset class="tm-form-row">
				<legend class="tm-form-label">
					{{ t('travelmanager', 'Type') }}
				</legend>
				<div class="tm-form-controls">
					<NcCheckboxRadioSwitch v-for="option in typeOptions"
						:key="option.type"
						v-model="editType"
						type="radio"
						name="trip-type"
						:value="option.type">
						{{ option.label }}
					</NcCheckboxRadioSwitch>
				</div>
			</fieldset>

			<div class="tm-form-row">
				<span class="tm-form-label">{{ t('travelmanager', 'Colour') }}</span>
				<div class="tm-form-controls">
					<!-- An NcButton as the trigger, not a bare one: Nextcloud's core
					     stylesheet claims every bare button (see the note in
					     CalendarBar.vue), and .button-vue is exactly what it excludes.
					     The swatch is then a plain span and needs no fighting. -->
					<!-- Not v-model: the picker models `string | undefined`, and '' is
					     neither a colour nor "none" to it. Mapped at the boundary so the
					     form can keep using '' throughout, which is also what the API
					     reads as "clear it". Both events are handled — the palette emits
					     update:modelValue, the Choose button emits submit. -->
					<NcColorPicker :model-value="editColor || undefined"
						@update:model-value="editColor = $event ?? ''"
						@submit="editColor = $event ?? ''">
						<NcButton variant="secondary">
							<template #icon>
								<span class="tm-swatch"
									:class="{ 'tm-swatch-empty': !editColor }"
									:style="editColor ? { backgroundColor: editColor } : {}" />
							</template>
							<!-- Not the hex: the swatch already shows the colour, and
							     "#ddcb55" is a value nobody reads. The two wordings still
							     say whether one is set, which the swatch alone cannot
							     convey to a screen reader. -->
							{{ editColor
								? t('travelmanager', 'Change colour')
								: t('travelmanager', 'Choose a colour') }}
						</NcButton>
					</NcColorPicker>
					<NcButton v-if="editColor" variant="tertiary" @click="editColor = ''">
						{{ t('travelmanager', 'Clear') }}
					</NcButton>
				</div>
			</div>

			<template #actions>
				<NcButton variant="secondary" @click="tripEditorOpen = false; tripEditorTarget = null">
					{{ t('travelmanager', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="!editName.trim() || savingTrip" @click="submitTrip">
					{{ tripEditorTarget ? t('travelmanager', 'Save') : t('travelmanager', 'Create') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog v-model:open="linkOpen"
			:name="t('travelmanager', 'Link a booking')"
			size="normal">
			<p v-if="linkTarget" class="tm-empty">
				{{ t('travelmanager', 'Linking to') }} “<strong>{{ tripLabel(linkTarget) }}</strong>”.
			</p>
			<p v-if="!linkLoading && linkCandidates.length === 0" class="tm-empty">
				{{ t('travelmanager', 'No bookings to show here.') }}
			</p>
			<ul v-else class="tm-list">
				<li v-for="item in linkCandidates" :key="item.id" class="tm-list-item">
					<div class="tm-list-item-info">
						<strong>{{ bookingLabel(item) }}</strong>
						<span class="tm-meta">{{ bookingMeta(item) }}</span>
					</div>
					<NcButton v-if="item.tripId === linkTarget?.id" variant="tertiary" @click="onUnlink(item.id)">
						{{ t('travelmanager', 'Unlink') }}
					</NcButton>
					<NcButton v-else variant="secondary" @click="onLink(item.id)">
						{{ t('travelmanager', 'Link') }}
					</NcButton>
				</li>
			</ul>
			<ListFooter :list="linkWindow" />
			<template #actions>
				<NcButton variant="primary" @click="linkOpen = false">
					{{ t('travelmanager', 'Done') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog v-model:open="deleteTripOpen"
			:name="t('travelmanager', 'Delete trip?')"
			size="small">
			{{ t('travelmanager', 'This deletes the trip. Its bookings are kept and simply unlinked, so you can re-group them later. This cannot be undone.') }}
			<template #actions>
				<NcButton variant="secondary" @click="deleteTripOpen = false">
					{{ t('travelmanager', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" :disabled="deletingTrip" @click="confirmDeleteTrip">
					{{ t('travelmanager', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>
