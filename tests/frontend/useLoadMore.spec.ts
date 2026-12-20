import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref } from 'vue'
import { useLoadMore } from '../../src/useLoadMore'

class FakeObserver {
	static live: FakeObserver[] = []
	constructor(private callback: (entries: { isIntersecting: boolean }[]) => void) {}
	observe(): void { FakeObserver.live.push(this) }
	disconnect(): void { FakeObserver.live = FakeObserver.live.filter((o) => o !== this) }
	report(isIntersecting: boolean): void { this.callback([{ isIntersecting }]) }
}

const mount = () => {
	const list = { items: ref<unknown[]>([1]), hasMore: ref(true), loading: ref(false) }
	const loadMore = vi.fn(async () => {})
	const app = createApp(defineComponent({
		setup() {
			const sentinel = useLoadMore(list, loadMore)
			return () => h('span', { ref: sentinel })
		},
	}))
	app.mount(document.createElement('div'))
	return { list, loadMore, unmount: () => app.unmount() }
}

describe('useLoadMore', () => {
	beforeEach(() => {
		FakeObserver.live = []
		vi.stubGlobal('IntersectionObserver', FakeObserver)
	})
	afterEach(() => vi.unstubAllGlobals())

	it('loads when the end comes into view, once', async () => {
		const { loadMore } = mount()
		await nextTick()
		expect(FakeObserver.live).toHaveLength(1)
		FakeObserver.live[0]!.report(false)
		expect(loadMore).not.toHaveBeenCalled()
		FakeObserver.live[0]!.report(true)
		expect(loadMore).toHaveBeenCalledTimes(1)
		// Nothing arrived, as after a failure: trying again is the button's job.
		await nextTick()
		expect(FakeObserver.live).toHaveLength(0)
	})

	it('looks again when rows arrive, in case they did not fill the view', async () => {
		const { list, loadMore } = mount()
		await nextTick()
		FakeObserver.live[0]!.report(true)
		list.items.value = [1, 2]
		await nextTick()
		FakeObserver.live[0]!.report(true)
		expect(loadMore).toHaveBeenCalledTimes(2)
	})

	it('waits while the list is being replaced, and stops at its end', async () => {
		const { list } = mount()
		await nextTick()
		list.loading.value = true
		await nextTick()
		expect(FakeObserver.live).toHaveLength(0)
		list.loading.value = false
		await nextTick()
		expect(FakeObserver.live).toHaveLength(1)
		list.hasMore.value = false
		await nextTick()
		expect(FakeObserver.live).toHaveLength(0)
	})

	it('stops observing when its list goes away', async () => {
		const { unmount } = mount()
		await nextTick()
		unmount()
		expect(FakeObserver.live).toHaveLength(0)
	})
})
