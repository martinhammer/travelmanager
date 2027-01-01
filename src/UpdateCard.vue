<script setup lang="ts">
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import ChevronLeftIcon from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRightIcon from 'vue-material-design-icons/ChevronRight.vue'
import EmailEditOutlineIcon from 'vue-material-design-icons/EmailEditOutline.vue'
import { t } from '@nextcloud/l10n'
import type { Booking, BookingUpdate } from './api'
import { decodeHtmlEntities } from './bookings'
import { formatDay } from './grid'
import { updateFieldLabel, updateValueLabel } from './labels'
import { shownUpdate, updateRows } from './updates'

/**
 * What a later email would change on the booking, for the user to apply or reject.
 * One update at a time, oldest first. A neutral box, as Mail shows an invitation:
 * nothing is wrong, there is something to decide.
 */
const props = defineProps<{
	booking: Booking
	/** The pending ones, oldest first. At least one. */
	updates: BookingUpdate[]
	/** Id of the email the booking was opened from, whose update is then shown. */
	messageId: number | null
	/** A request is under way, so no second one may start. */
	busy: boolean
}>()

const emit = defineEmits<{
	apply: [update: BookingUpdate]
	reject: [update: BookingUpdate]
	/** Follow the link to the email. */
	openMessage: [id: number]
}>()

const chosen = ref<number | null>(null)
const index = computed(() => shownUpdate(props.updates, chosen.value, props.messageId))
const update = computed((): BookingUpdate | undefined => props.updates[index.value])
const rows = computed(() => update.value?.plan ? updateRows(props.booking, update.value.plan) : [])

const step = (by: number): void => {
	chosen.value = props.updates[index.value + by]?.id ?? chosen.value
}

// Split at the link, so that a translation can put it anywhere in the sentence.
const source = computed(() =>
	t('travelmanager', 'From {email}, received {date}.').replace('{date}', formatDay(update.value?.sentAt ?? null)).split('{email}'))
const subject = computed(() => {
	const message = update.value?.message
	return message
		? `“${decodeHtmlEntities(message.subject || t('travelmanager', '(no subject)'))}”`
		: t('travelmanager', 'an email that is no longer listed')
})
</script>

<template>
	<div v-if="update !== undefined" :class="$style.frame">
		<section :class="$style.card" :aria-label="t('travelmanager', 'Proposed update')">
			<div :class="$style.heading">
				<EmailEditOutlineIcon :size="20" />
				<h4 :class="$style.title">
					{{ t('travelmanager', 'Proposed update') }}
				</h4>
				<template v-if="updates.length > 1">
					<NcButton variant="tertiary"
						:disabled="index === 0"
						:aria-label="t('travelmanager', 'Previous update')"
						@click="step(-1)">
						<template #icon>
							<ChevronLeftIcon :size="20" />
						</template>
					</NcButton>
					<span :class="$style.count" aria-live="polite">
						{{ t('travelmanager', '{n} of {total}', { n: index + 1, total: updates.length }) }}
					</span>
					<NcButton variant="tertiary"
						:disabled="index === updates.length - 1"
						:aria-label="t('travelmanager', 'Next update')"
						@click="step(1)">
						<template #icon>
							<ChevronRightIcon :size="20" />
						</template>
					</NcButton>
				</template>
			</div>

			<p :class="$style.source">
				{{ source[0] }}<a v-if="update.message !== null"
					href="#"
					:class="$style.link"
					@click.prevent="emit('openMessage', update.message.id)">{{ subject }}</a><span v-else>{{ subject }}</span>{{ source[1] }}
			</p>

			<!-- The roles are what a table has anyway. They are spelled out because
			     a narrow panel lays the rows out as grids, and a browser stops
			     reading an element as a table once its display changes. -->
			<table :class="$style.table" role="table">
				<thead role="rowgroup">
					<tr role="row">
						<th role="columnheader" scope="col">
							{{ t('travelmanager', 'Field') }}
						</th>
						<th role="columnheader" scope="col">
							{{ t('travelmanager', 'Now') }}
						</th>
						<th role="columnheader" scope="col">
							{{ t('travelmanager', 'Proposed') }}
						</th>
					</tr>
				</thead>
				<tbody role="rowgroup">
					<tr v-for="(row, i) in rows" :key="i" role="row">
						<th role="rowheader" scope="row">
							{{ updateFieldLabel(row, booking.type) }}
						</th>
						<!-- A change a newer email decided is not made: what is there
						     stays, and the proposal is what is struck through. -->
						<td role="cell">
							<span v-if="row.now === null" :class="$style.old">—</span>
							<span v-else-if="row.replacedAt !== null">{{ updateValueLabel(row, row.now) }}</span>
							<del v-else :class="$style.old">{{ updateValueLabel(row, row.now) }}</del>
						</td>
						<td role="cell">
							<span v-if="row.proposed === null" :class="$style.old">—</span>
							<template v-else-if="row.replacedAt !== null">
								<del :class="$style.old">{{ updateValueLabel(row, row.proposed) }}</del>
								<span :class="$style.replaced">
									{{ t('travelmanager', 'Replaced by the {date} email', { date: formatDay(row.replacedAt) }) }}
								</span>
							</template>
							<strong v-else>{{ updateValueLabel(row, row.proposed) }}</strong>
						</td>
					</tr>
				</tbody>
			</table>

			<p :class="$style.note">
				{{ t('travelmanager', 'Fields this email doesn’t mention stay as they are.') }}
			</p>
			<div class="tm-actions">
				<NcButton variant="primary" :disabled="busy" @click="emit('apply', update)">
					{{ t('travelmanager', 'Apply update') }}
				</NcButton>
				<NcButton variant="error" :disabled="busy" @click="emit('reject', update)">
					{{ t('travelmanager', 'Reject') }}
				</NcButton>
			</div>
		</section>
	</div>
</template>

<style module>
.frame {
	container-type: inline-size;
	margin-block-end: 16px;
}

.card {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 12px;
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.heading {
	display: flex;
	align-items: center;
	gap: 8px;
	/* The arrows' height, so that the card does not jump between one and two. */
	min-height: var(--default-clickable-area);
	white-space: nowrap;
}

.title {
	flex: 1;
	min-width: 0;
	margin: 0;
	font-size: 1em;
	font-weight: bold;
	overflow: hidden;
	text-overflow: ellipsis;
}

.count {
	color: var(--color-text-maxcontrast);
}

.source {
	margin: 0;
	overflow-wrap: anywhere;
}

/* The server takes the underline off every link. */
.link {
	text-decoration: underline;
}

/* The server sets nowrap on every table, regular weight and a centred baseline on
   its cells, and a background on a hovered row. */
.table {
	width: 100%;
	table-layout: fixed;
	white-space: normal;
	font-size: 0.9em;
	line-height: 1.4;
	background-color: var(--color-background-hover);
	border-radius: var(--border-radius-element, 8px);
}

.table tbody tr:not(:global(.group-header)):hover {
	background-color: transparent;
}

.table th,
.table td {
	padding: 6px 10px;
	vertical-align: top;
	overflow-wrap: anywhere;
}

.table th {
	color: var(--color-text-maxcontrast);
}

.table thead th {
	font-weight: bold;
}

.table thead th:first-child {
	width: 30%;
}

.table tbody th,
.table tbody td {
	border-block-start: 1px solid var(--color-border);
}

.table strong {
	font-weight: bold;
}

.old {
	color: var(--color-text-maxcontrast);
}

.replaced {
	display: block;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.note {
	margin: 0;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

/* No room for three columns: the field's name goes on a line of its own. */
@container (width < 400px) {
	.table,
	.table thead,
	.table tbody {
		display: block;
	}

	.table tr {
		display: grid;
		grid-template-columns: 1fr 1fr;
	}

	.table tbody tr {
		border-block-start: 1px solid var(--color-border);
		padding-block: 6px;
	}

	.table tbody th,
	.table tbody td {
		border: 0;
		padding-block: 0;
	}

	.table tbody th {
		grid-column: 1 / -1;
		font-size: 0.9em;
	}

	/* "Field" heads no column any more; still there to be read out. */
	.table thead th:first-child {
		position: absolute;
		width: 1px;
		height: 1px;
		padding: 0;
		overflow: hidden;
		clip-path: inset(50%);
	}
}
</style>
