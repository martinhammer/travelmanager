/**
 * Tags overlapping calls so that only the most recent one acts on its result.
 *
 * Each call to the returned function starts a turn and gets back a check that
 * stays true only until the next turn starts. For anything whose responses can
 * settle in a different order than the requests went out — an older answer must
 * not replace a newer one.
 */
export const latestOnly = (): (() => () => boolean) => {
	let generation = 0
	return () => {
		const mine = ++generation
		return () => mine === generation
	}
}

/**
 * Remembers the work started last, for whoever has to wait until it is done
 * without having started it.
 */
export const lastStarted = (): {
	track: <T>(work: Promise<T>) => Promise<T>
	settled: () => Promise<void>
} => {
	let last: Promise<unknown> = Promise.resolve()
	return {
		track: (work) => {
			last = work
			return work
		},
		/** Also waits for what is started meanwhile. How it ended is not told. */
		settled: async () => {
			let awaited: Promise<unknown>
			do {
				awaited = last
				await awaited.catch(() => {})
			} while (awaited !== last)
		},
	}
}
