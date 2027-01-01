/**
 * Shared behaviour for the sortable grids (Messages, Bookings).
 *
 * Kept apart from either view's own module so neither has to import the other,
 * and free of @nextcloud/* imports so it stays unit-testable standalone (§7 of
 * CLAUDE.md). Column *labels* deliberately live in the component, where `t()`
 * can see them as literal strings.
 */

/** Which way a column is ordered. */
export type SortDirection = 'asc' | 'desc'

/**
 * A sortable column: its key, the direction its first click applies, and —
 * for the rare column with more than two orderings — the modes its heading
 * cycles through. `D` is the grid's own direction type, so a grid that only
 * ever sorts asc/desc never has to handle a mode it cannot reach.
 */
export interface SortColumn<K extends string, D extends string = SortDirection> {
	key: K
	defaultDirection: D
	cycle?: D[]
}

/**
 * The direction a column should take when the user clicks its heading: its own
 * default on first click, then the next mode on every click after that —
 * flipping asc/desc, or stepping through the column's `cycle` when it has one.
 *
 * Defaults differ by column type — dates and counts open descending (newest,
 * most attempts: what you came to look at), text ascending (A→Z, which is what
 * "sort by name" means to everyone).
 * @param columns the grid's column definitions
 * @param column the heading that was clicked
 * @param current the column currently sorted on
 * @param direction the direction currently applied
 */
export const nextSortDirection = <K extends string, D extends string = SortDirection>(
	columns: SortColumn<K, D>[],
	column: K,
	current: K,
	direction: D,
): D => {
	const definition = columns.find((c) => c.key === column)
	if (column !== current) {
		return definition?.defaultDirection ?? ('desc' as D)
	}
	const cycle = definition?.cycle ?? (['asc', 'desc'] as D[])
	return cycle[(cycle.indexOf(direction) + 1) % cycle.length]
}

/**
 * The ▲/▼ next to the column currently sorted on, empty for the others. Shared
 * by every grid — they differ only in which state they pass in. Any mode other
 * than asc/desc (the Bookings grid's 'smart' travel order) gets a ◆: it runs
 * forward from today and then back through the past, so an arrow either way
 * would misdescribe most of the list.
 * @param active the column the grid is sorted on
 * @param column the column being rendered
 * @param direction the direction currently applied
 */
export const sortMarker = (active: string, column: string, direction: string): string => {
	if (active !== column) {
		return ''
	}
	switch (direction) {
	case 'asc':
		return '▲'
	case 'desc':
		return '▼'
	default:
		return '◆'
	}
}

/**
 * Today as a local YYYY-MM-DD, for comparing against travel dates.
 *
 * Deliberately *not* `toISOString().slice(0, 10)`: that is the UTC date, which is
 * the wrong day either side of midnight for most of the world. Travel times are
 * local wall-clock with no offset (V8), so the only coherent comparison is
 * against the viewer's own calendar date.
 *
 * Day granularity, not instant: a trip that starts later today has started as
 * far as anyone is concerned, and asking "is it current?" at 09:55 about a
 * 15:20 flight should not answer "no, that is the future".
 * @param now the reference point; injectable so tests do not depend on today
 */
export const localDate = (now: Date = new Date()): string => {
	const pad = (value: number): string => String(value).padStart(2, '0')
	return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
}

/**
 * Format a travel span for a grid column: the start date, plus the end date when
 * it differs. Dates only — the time of day belongs in the expanded row, and a
 * column has to stay scannable.
 *
 * No timezone conversion (V8): these are local wall-clock at the destination,
 * which is why they are sliced as strings rather than parsed as instants.
 * @param start the start of the span, or null
 * @param end the end of the span, or null
 */
export const formatSpan = (start: string | null, end: string | null): string => {
	const from = (start ?? '').slice(0, 10)
	if (!from) {
		return ''
	}
	const to = (end ?? '').slice(0, 10)
	return to && to !== from ? `${from} → ${to}` : from
}

/**
 * Format an ATOM timestamp for display in the viewer's own locale/timezone.
 * Unlike booking *travel* times (local wall-clock at the destination, never
 * converted — see V8), these are real instants, so converting is correct.
 * @param value the ATOM timestamp, or null
 */
export const formatTimestamp = (value: string | null): string => {
	if (!value) {
		return ''
	}
	const date = new Date(value)
	if (Number.isNaN(date.getTime())) {
		return value
	}
	return date.toLocaleString()
}

/**
 * The day of an ATOM timestamp in the viewer's own locale, where the time of day
 * says nothing: when an email was sent.
 * @param value the ATOM timestamp, or null
 */
export const formatDay = (value: string | null): string => {
	const date = new Date(value ?? '')
	return Number.isNaN(date.getTime()) ? value ?? '' : date.toLocaleDateString()
}
