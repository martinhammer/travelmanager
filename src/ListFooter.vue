<script setup lang="ts" generic="T, P">
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { type ListWindow, PAGE_SIZE } from './listWindow'
import { useLoadMore } from './useLoadMore'

/**
 * The end of a paged list: how much of it is shown, and the rest of it.
 *
 * Scrolling here loads the next page. The button does the same for a keyboard or
 * a screen reader, and after a failed load.
 */
const props = defineProps<{ list: ListWindow<T, P> }>()

const { items, total, loading, loadingMore, hasMore } = props.list

const loadMore = async (): Promise<void> => {
	try {
		await props.list.loadMore()
	} catch (e) {
		showError(t('travelmanager', 'Could not load more'))
	}
}

const sentinel = useLoadMore({ items, hasMore, loading }, loadMore)

// Nothing to say about a list that fits on one page.
const isLong = computed(() => items.value.length > 0 && (hasMore.value || total.value > PAGE_SIZE))

const progress = computed(() => n(
	'travelmanager',
	'Showing {shown} of {total}',
	'Showing {shown} of {total}',
	total.value,
	{ shown: items.value.length.toLocaleString(), total: total.value.toLocaleString() },
))
</script>

<template>
	<div v-if="isLong" class="tm-list-footer">
		<span ref="sentinel" class="tm-list-sentinel" aria-hidden="true" />
		<span class="tm-meta" role="status">{{ progress }}</span>
		<NcLoadingIcon v-if="loadingMore" :size="20" />
		<NcButton v-if="hasMore"
			variant="tertiary"
			:disabled="loading || loadingMore"
			@click="loadMore">
			{{ t('travelmanager', 'Load more') }}
		</NcButton>
	</div>
</template>
