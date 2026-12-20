# Paging and server-side lists — spec

Status: **implemented** (2026-12-20); where the code differs
from the text, an **Implemented:** note says how and why. Roadmap item **#17**. Lands
**before, or together with,** `docs/mailbox-cursor-spec.md` (#1): the cursor
brings old mail in bulk, and today's lists would silently stop showing it.

## 1. Why

What the code does today (1.19.0):

- **Messages stops at 200 rows, silently.** `MessageController::index` calls
  `ProcessedMessageMapper::findAllForUser($uid, $status)` with its default
  `$limit = 200`. The view's filter chips, its sort and the navigation's
  "needs attention" counter (`attentionCount` in `src/store.ts`) all run on
  those 200 rows, so past that point they are wrong and nothing says so.
- **Each message row carries `lastResponse`**, the raw model output of up to
  20 000 characters. 200 rows can be about 4 MB per load, for a column that is
  read only when someone expands one row.
- **Bookings loads every row with `details`** (`BookingController::index` →
  `listBookings`), the type-specific JSON the grid never shows.
- **`store.ts` `reload()` loads all three collections in one go**, and every
  sort, filter, count, trip span, duplicate mark and sidebar cross-link is
  derived on the client from those arrays (`allTripRows`, `draftBookingCount`,
  `attentionCount`, `availableTypes`, `hasPossibleDuplicate`,
  `bookingsFromMessage`, `messageForBooking`, `navigation.ts` `entitiesFor`).

At a few hundred rows this is fine. The cursor (#1) reads the whole mailbox, so
thousands of messages and hundreds of bookings become normal, and every one of
those client-side derivations either breaks or gets slow.

## 2. Scope

In:
- Server-side **paging, sorting and filtering** for Messages and Bookings.
- **Server-side counts** for the navigation and the filter chips' facts.
- `lastResponse` **on demand**, as `bodyText` already is.
- A **date-range query** for the calendar.
- **Slim trip rows** with server-derived span and type lozenges, for the Trips
  grid, the calendar's trip bars and the trip picker.
- **Detail endpoints** so the sidebar no longer needs every row in memory.
- **Refresh re-reads the current window** (what is on screen), not everything.
- Indexes from the code review (`messages.status`, `tasks.created_at`) plus the
  ones the new queries need.

Out:
- Search (#8). The list endpoints reserve the parameter name `q` for it and
  ignore it for now.
- Paging Trips. A trip is a few weeks of travel; even a heavy traveller has
  tens a year. Trips stay one slim list, sorted and filtered on the client as
  today (§3.7). Revisit only if a user passes ~1000 trips.
- Changes to backup/export: it already goes through `findAllOldestFirst` and is
  unaffected.

## 3. API

All endpoints stay OCS, `#[NoAdminRequired]`, partitioned by `user_id`.
Regenerate `openapi.json` (`composer openapi`) and the types in
`ResponseDefinitions.php`.

### 3.1 The list envelope

The two paged list endpoints change their response from a bare list to:

```json
{ "items": [ ... ], "total": 1240, "offset": 0, "limit": 100 }
```

- `offset` (default 0) and `limit` (default 100, clamped to 1–500).
- `total` is the count **under the same filter**, ignoring offset/limit.
- **Offset paging, not keyset.** The lists sort on eight different columns,
  some computed (the smart travel order, trip name); keyset cursors over those
  are a lot of code for a per-user list of a few thousand rows. The cost of
  offset paging is that a row inserted while you scroll shifts later pages by
  one, so the client **dedups by `id`** when it appends a page (§5.1). Every
  ordering ends with `id` as a tie-break so pages are deterministic.
- This is a breaking change to the two list responses. The only consumer is
  this app's own frontend; note it in the CHANGELOG.

The parsing and validation of list parameters (filter names, sort keys,
direction, clamping, the `today` date) goes into a **pure, dependency-free**
`Service/ListQuery` (plus `Dto/BookingListQuery`, `Dto/MessageListQuery`), unit
tested like `QueuePlanner`. An unknown filter or sort key is a 400
(`OCSBadRequestException`), not a silent fallback. The mappers translate the
typed query to SQL.

### 3.2 `GET /api/messages` — paged ledger

Parameters: `filter`, `sort`, `direction`, `offset`, `limit`. `messageId`
keeps working exactly as today (lookup by RFC Message-ID, returns a one-item
envelope or an empty one). `status` is accepted as an alias of `filter` for one
release.

**Filters** (same meaning as `filterMessagesByStatus` in `src/messages.ts`):

| filter | SQL condition (plus `user_id = ?`) |
|---|---|
| `all` | none |
| `attention` | `status IN ('failed','dropped') AND discarded = false` |
| `waiting` | `status IN ('queued','processing')` |
| `discarded` | `discarded = true` |
| any real status | `status = ?` (discarded rows included, as today) |

**Sorts** (`MESSAGE_COLUMNS`): `received` (default, desc), `processed`,
`attempts`, `subject`, `sender`, `status`.
- `received`: `sent_at` then `processed_at`, nulls last in both directions,
  then `id`. This is today's `findAllForUser` order.
- `subject`, `sender`: `LOWER(col)`, nulls last.
  **Implemented:** empty text sorts last too, like null, as the client did; the
  same for `title`, `provider` and `reference` in §3.4.
- `status`: **a fixed rank, not the translated label.** The client sorted on
  the label shown, which the server cannot know. Rank, ascending: failed,
  dropped, queued, processing, related, no_booking, processed (attention
  first, then waiting, then settled). A `CASE` expression in the mapper; the
  rank list lives in `ProcessedMessage` beside the status constants. Record
  this change in the decision (§8).

**Slim row.** The list row is today's `TravelManagerMessage` **minus
`lastResponse`**, plus `hasResponse: bool` (`last_response IS NOT NULL`), so the
grid can still say whether an expand has anything to show. Select the columns
explicitly; never `SELECT *` on this table in a list (it drags `body_text` and
`last_response` through PHP even when not serialised).

### 3.3 `GET /api/messages/{id}` — one message in full

New. Returns the full row **including `lastResponse`**, plus what the sidebar
and the expanded row need to cross-link:

```json
{
  "message": { ...TravelManagerMessage... },
  "createdBookings": [ BookingSummary ],
  "relatedBookings": [ BookingSummary ]
}
```

- `createdBookings`: bookings with `source_message_id = message.message_id`
  (today `bookingsFromMessage`).
- `relatedBookings`: bookings whose ids are in `related_booking_ids` (today
  `relatedBookings`), user-partitioned, missing ids dropped.
- `BookingSummary` is the slim booking row of §3.4.

**Implemented:** the response also has `duplicates: [ BookingSummary ]`, the live
bookings that those this email created may be the same as. The sidebar lists them
on a message, and no longer has every booking to find them in.

`GET /api/messages/{id}/body` stays as it is.

### 3.4 `GET /api/bookings` — paged bookings

Parameters: `filter`, `type`, `trip`, `sort`, `direction`, `today`, `offset`,
`limit`, and the range parameters of §3.5. `reviewState` is accepted as an
alias of `filter` for one release.

**Filters** (`filterBookings` in `src/bookings.ts`):

| param | condition |
|---|---|
| `filter=all` | none |
| `filter=draft\|confirmed\|discarded\|archived` | `review_state = ?` |
| `filter=duplicates` | the row has a possible duplicate (below) |
| `type=<slug>` | `type = ?` (`all` = none) |
| `trip=<id>` | `trip_id = ?` |
| `trip=none` | `trip_id IS NULL` |
| `trip=link:<id>` | `trip_id = ? OR (trip_id IS NULL AND review_state = 'confirmed')` — the "Link bookings" dialog's pool (`linkDialogBookings`) |

**Possible duplicate**, as `hasPossibleDuplicate`: the row's
`duplicate_group_id` is not null, its own `review_state` is not
discarded/archived, and `EXISTS` another booking of the same user with the same
`duplicate_group_id`, a different `id`, and a `review_state` that is not
discarded/archived. Uses the existing `tm_book_user_dupgroup` index.

**Sorts** (`BOOKING_COLUMNS`): `travel` (default, `smart`), `added`, `title`,
`trip`, `type`, `provider`, `reference`, `reviewState`.
- **`travel` + `smart`** needs the user's local date, because times are local
  wall-clock and the server must not guess a timezone. The client sends
  `today=YYYY-MM-DD` (`localDate()` from `src/grid.ts`); missing or malformed
  is a 400 when `smart` is requested. Order, as `sortBookings`:
  1. rank: 0 when `start_date` is set and
     `SUBSTR(COALESCE(end_date, start_date), 1, 10) >= :today`; 1 when set and
     earlier; 2 when `start_date` is null;
  2. rank 0 by `start_date` asc; rank 1 by `start_date` desc; rank 2 by
     `created_at` desc;
  3. `id`.
  Express the per-rank direction as two `CASE` sort keys
  (`CASE WHEN rank=0 THEN start_date END ASC, CASE WHEN rank=1 THEN start_date END DESC`)
  so it works on SQLite, MySQL and Postgres alike.
  **Implemented:** the rank compares `COALESCE(end_date, start_date)` with the
  start of `:today` as a datetime. PostgreSQL has no `SUBSTR` for timestamps.
  And `smart` is the default only when `today` is sent: a request with neither
  `direction` nor `today` gets plain `desc` rather than a 400, so a bare
  `GET /api/bookings` and the old `?reviewState=` still work.
- `travel` asc/desc: `start_date`, nulls last.
- `trip`: `LEFT JOIN` trips on `id` (and `user_id`), `LOWER(trips.name)`, nulls
  (unlinked) last.
- `title`, `provider`, `reference`: `LOWER(col)`, nulls last. Titles holding
  HTML entities (code review item 17) sort on the stored text; acceptable.
- `type`, `reviewState`: plain, then `id`.

**Slim row** (`BookingSummary`): today's `TravelManagerBooking` **minus
`details`**, plus `hasPossibleDuplicate: bool` computed by the same `EXISTS`
(as a selected expression). The grid, the calendar duplicate mark and the trip
picker read this flag instead of scanning every booking.

### 3.5 The calendar: a date range

`GET /api/bookings?from=YYYY-MM-DD&to=YYYY-MM-DD&details=1` returns the bookings
**overlapping** the range, inclusive:

```
start_date IS NOT NULL
AND SUBSTR(start_date, 1, 10) <= :to
AND SUBSTR(COALESCE(end_date, start_date), 1, 10) >= :from
```

**Implemented:** as datetimes, `start_date` before the day after `:to` and
`COALESCE(end_date, start_date)` at or after the start of `:from`. Same days, but
it runs on PostgreSQL and the condition on `start_date` can use the index.

- `details=1` is allowed **only together with a range**, and adds `details` to
  each row: the bars' labels need the legs (`segmentLabel`, `bookingItems`).
- `filter` still applies; the calendar sends `filter=visible` (a new filter
  meaning `review_state NOT IN ('discarded','archived')`, i.e.
  `HIDDEN_REVIEW_STATES`) or `filter=all` when "Show archived & discarded" is
  on. `hasPossibleDuplicate` is computed against **all** of the user's bookings,
  as the calendar does today, so hiding a partner does not clear the mark.
- Sort: `start_date`, then `id`. `limit` defaults to 500 for a range request;
  a month that somehow exceeds it shows a notice ("Some bookings in this month
  are not shown") rather than drawing a partial month silently.
- The client asks for the **visible grid** (`monthWeeks` first to last day,
  ghost days included), not the calendar month.
- Undated bookings never appear on the calendar, as today.

Add `tm_book_user_start (user_id, start_date)` for this and for the smart sort.

### 3.6 `GET /api/bookings/{id}` — one booking in full

Keeps returning the full booking with `details`, and gains:

```json
{
  "booking": { ...TravelManagerBooking... },
  "sourceMessage": MessageSummary | null,
  "duplicates": [ BookingSummary ],
  "trip": TripSummary | null
}
```

- `sourceMessage`: the slim message row (§3.2) with `message_id =
  booking.source_message_id` (today `messageForBooking`, or the
  `findMessageBySourceId` round trip in `navigation.ts`).
- `duplicates`: today's `possibleDuplicates` — same group, other id, neither
  discarded nor archived (empty when this booking is itself discarded or
  archived).
- `trip`: the slim trip row of §3.7.

This **changes the shape** of an existing endpoint; the frontend is its only
caller. The mutation endpoints (`PUT`, `review`, `trip`, `duplicate`) keep
returning the bare booking.

### 3.7 Trips: slim rows with derived facts

`GET /api/trips` keeps returning every trip (no paging, §2), but each row gains
what `tripRows` derives today from the full booking list:

```json
{ ...TravelManagerTrip..., "spanStart": "2026-03-01", "spanEnd": "2026-03-09",
  "bookingTypes": ["accommodation","flight"], "bookingCount": 4 }
```

One grouped query over bookings per user:
`MIN(start_date)`, `MAX(COALESCE(end_date, start_date))`, `COUNT(*)`, and the
distinct types (`GROUP BY trip_id, type` then folded in PHP, which avoids
`GROUP_CONCAT`/`STRING_AGG` dialect differences). **All linked bookings count,
whatever their review state**, exactly as `tripSpan` does today. The client
keeps computing `period` from `spanStart`/`spanEnd` and today's local date
(`tripPeriod`), and keeps sorting and filtering the Trips grid itself.

**Implemented:** `MAX` leaves out a booking that has an end but no start, which
places nothing on a calendar. `tripSpan` did the same.

`GET /api/trips/{id}` is new: `{ "trip": ..., "bookings": [ BookingSummary ] }`,
the bookings in travel order (`start_date` asc, nulls last, then `id`), for the
sidebar's trip card.

### 3.8 `GET /api/summary` — counts

New, one cheap call that the navigation and the toolbars read:

```json
{
  "draftBookings": 3,
  "messagesNeedingAttention": 2,
  "possibleDuplicates": 1,
  "bookingTypes": ["accommodation", "car", "flight"],
  "messages": 1240,
  "bookings": 312
}
```

- `draftBookings` → the Bookings nav counter (today `draftBookingCount`).
- `messagesNeedingAttention` → the Messages nav counter (today
  `attentionCount`), with the `attention` filter's condition.
- `possibleDuplicates`: count of bookings matching `filter=duplicates`, for a
  future badge on the chip; cheap, and saves a second design pass.
- `bookingTypes` → which type filters to offer (today `availableTypes`):
  `SELECT DISTINCT type`.
- `messages`, `bookings`: totals, for the empty states ("Nothing ingested yet"
  versus "Nothing matches this filter").

`COUNT` queries ride the `(user_id, status)` and `(user_id, review_state)`
indexes.

## 4. Indexes — one new migration

`Version2700Date2026122x000000` (do not edit a shipped migration). Each guarded
by `hasIndex`:

| index | table | columns | for |
|---|---|---|---|
| `tm_msg_status` | messages | `status` | instance-wide `countByStatus`, `findByStatus`, `findUserIdsWithStatus` (review, code-review line 300) |
| `tm_task_created` | tasks | `created_at` | the hourly budget's rolling count (`countCreatedSince`) |
| `tm_msg_user_sent` | messages | `user_id, sent_at` | the default Messages order |
| `tm_book_user_start` | bookings | `user_id, start_date` | calendar range, smart sort |

The existing `tm_msg_user_status`, `tm_book_user_review`,
`tm_book_user_type_start`, `tm_book_user_trip` and `tm_book_user_dupgroup`
cover the filters.

## 5. Frontend

### 5.1 `store.ts`

The module keeps its role (module-level refs, no provide/inject) but stops
holding "everything":

- `summary: Ref<Summary>` from `/api/summary`.
- `trips: Ref<TripSummary[]>` from `/api/trips` (all, slim). `allTripRows`,
  `tripNames`, `tripColors` derive from it; `TripRow` loses its `bookings`
  array in favour of `bookingCount` (the Trips grid shows count and types; the
  sidebar fetches the list, §5.4).
- One **list window** per paged view:

  ```ts
  interface ListWindow<T> {
    items: T[]; total: number; loading: boolean; failed: boolean
  }
  ```

  with `loadFirst(params)`, `loadMore()` and `refreshWindow()`. `loadMore`
  appends the next page and **drops any id already present** (offset drift,
  §3.1). Each window guards its own requests with `latestOnly()` from
  `src/latest.ts`, so a filter change that lands before an older page
  response wins (code review item 19, kept).
  **Implemented:** the window also has `loadingMore` and `hasMore`, and counts the
  rows the server has sent instead of using `items.length` as the next offset.
  After a dropped repeat, `items.length < total` would stay true for ever and the
  last page be asked for again and again.
- **`reload()` re-reads what is on screen:** `summary`, `trips`, the active
  view's window via `refreshWindow()` and the open detail (§5.4). It never
  reloads a view that is not mounted.
- `refreshWindow()` asks for `offset=0, limit=max(100, items.length)` capped at
  500, so a Refresh after scrolling three pages keeps those three pages and the
  scroll position. Past 500 loaded rows it re-reads the first 500 and drops the
  rest; acceptable.
- `draftBookingCount`, `attentionCount` and `availableTypes` read `summary`.

Mutations (confirm, discard, retry, link, delete…) keep calling `reload()`
afterwards as today; that now means the summary plus one window instead of three
full collections.

### 5.2 Lists: Messages and Bookings

- A change to a filter chip, the type filter or the sort (`messagesList` /
  `bookingsList` in `navigation.ts`) calls `loadFirst` with the new params
  instead of re-filtering in memory. The refs stay in `navigation.ts` so they
  still survive a view switch; on returning to a view its window is re-read
  (`refreshWindow`), not kept stale.
- **Loading as you scroll** (Martin, 2026-12-20): an
  `IntersectionObserver` on a sentinel after the last row (`rootMargin`
  ~400px, **`root: null`**, the viewport: whichever element scrolls at a given
  width, the content area on desktop or the page on a phone or installed PWA,
  the sentinel still counts as visible only when it is on screen, so one
  setting works for every layout) calls `loadMore()` while
  `items.length < total`. Under the list, a small line reads
  "Showing 100 of 1,240" (`n()` for the plural), and while `loadMore` is
  running a `NcLoadingIcon`. **A tertiary "Load more" button stays under the
  list whenever more rows exist**, as the keyboard and screen-reader path and
  the fallback if the observer does not fire.
  **Implemented:** no `rootMargin`; the sentinel itself is 400px tall and reaches
  up over the last rows (`.tm-list-sentinel`). The margin only grows the viewport,
  and Nextcloud's content area, which scrolls inside it, still clips the sentinel,
  so on a wide window the next page would load only at the very end.
- Put the observer in one small composable (`src/useLoadMore.ts`) used by both
  views; it disconnects on unmount.
- The empty states use `summary.messages` / `summary.bookings` to tell
  "nothing yet" from "nothing matches".
- The "an open detail is hidden by the filter" logic in `MessagesView`
  (lines ~40-45) now asks the window (`items.some`) and simply leaves the
  sidebar open when the row is not loaded; the sidebar no longer depends on the
  row being in the list.
  **Implemented:** opening a record does clear a filter that hides it, here and in
  Bookings. The record the panel loads is compared with the filter, once per
  opening. A message's raw text, response, Retry and Discard are only in its row,
  so leaving it hidden cost more than this assumed.
- **Expanding a Messages row** fetches `GET /api/messages/{id}` once and caches
  it by id in the view until the next `reload()`; the body (`/body`) is fetched
  as today. `messageNotices(item, created, related)` takes the arrays from that
  response instead of the global bookings.
  **Implemented:** `messageNotices(item, created)`. No notice needs the related
  bookings, and each created one carries its own `hasPossibleDuplicate`.
- The pure sort/filter helpers that only served in-memory lists
  (`filterMessagesByStatus`, `sortMessages`, `filterBookings`,
  `filterByReviewState`, `sortBookings`, `bookingTypes`, `draftCount`,
  `needsAttention` as a list counter) move to the server. Delete them with
  their vitest cases once nothing imports them, after porting each case to the
  PHP tests (§7) so the behaviour is still pinned. Keep `unresolved`,
  `retryable` and the label helpers: they decide per-row controls.

### 5.3 Calendar

- `CalendarView` loads the visible grid's range (§3.5) when the month or the
  "Show archived & discarded" switch changes, through its own
  `latestOnly()`-guarded loader, and keeps a small in-memory cache keyed by
  `from|to|showAll` that `reload()` clears. Paging month to month back and
  forth does not refetch.
- Trip bars come from the slim `trips` (`spanStart`/`spanEnd`), so a trip
  whose bookings are partly outside the visible weeks still draws its full
  span, as today.
- `hasPossibleDuplicate(all, booking)` becomes `booking.hasPossibleDuplicate`.
- `monthSummary`, `firstDraft`, `firstDuplicate` keep working on the loaded
  items, which cover the whole visible month.

### 5.4 Detail sidebar and navigation

- The sidebar loads its own record when the route's detail changes:
  `GET /api/bookings/{id}`, `/api/trips/{id}` or `/api/messages/{id}`, into a
  `detail` ref in `store.ts` (guarded by `latestOnly()`). `reload()` re-reads
  it. `DetailSidebar` stops taking `bookings/trips/messages` props and reads
  the loaded record and its relations (§3.3, §3.6, §3.7).
- `navigation.ts` `entitiesFor`/`byId` and the `findMessageBySourceId` fallback
  are replaced by the loaded detail: the back-button caption (`detailLabel`) is
  computed from the record the sidebar has, and opening "the email that
  created this booking" navigates by the `sourceMessage.id` the booking detail
  returned. A deep link to a booking, trip or message that is not in any loaded
  page now just works.
- A 404 on a detail load closes the panel with the existing "not found" empty
  content, as an unknown id does today.

### 5.5 Dialogs

- **Trip picker** (`TripPickerDialog`): reads the slim trips
  (`suggestedTrips` uses `spanStart`/`spanEnd` instead of the derived
  `start`/`end`; the logic is unchanged). No booking list needed.
- **Link bookings** dialog (`AppDialogs`): pages
  `GET /api/bookings?trip=link:<id>&sort=travel&direction=smart&today=…`
  with the same scroll loading. `linkDialogBookings` goes server-side.
- **Delete booking** and the others that read `bookings` only for the record
  being acted on take it from the loaded detail.

## 6. What the user sees

Nothing new except: lists open faster, the counters are right at any size, a
"Showing X of Y" line under long lists, and the Messages status column sorts
attention-first rather than alphabetically by label. Refresh keeps the rows
already scrolled into view.

## 7. Tests

PHP (standalone where pure, as today):
- `ListQueryTest` (pure): every filter and sort key, `alias` parameters, clamp
  of `limit` and `offset`, `today` required for smart and validated, unknown
  values rejected, `details` only with a range.
- Mapper queries need a database, which the standalone bootstrap does not
  have. Add `tests/integration/Db/*MapperTest.php`, run **inside a server
  checkout** (the existing "or inside a server checkout" mode of
  `composer test:unit`, and CI's matrix). Port each vitest case of
  `sortBookings` (smart order around today, past/upcoming boundary on the end
  date, undated last), `filterByReviewState` (duplicates with discarded
  partners), `filterMessagesByStatus` and the message `received` order, plus:
  paging covers every row exactly once across pages; `total` matches the
  filter; the range overlap at both edges; trip aggregates with undated and
  multi-day bookings; user isolation on every new query. These are also the
  "mapper tests on MySQL and Postgres" the roadmap's housekeeping list wants,
  so run them on all three databases in CI.
- `MessageController`/`BookingController`: list rows carry no `lastResponse` /
  `details`; detail endpoints carry them.

Frontend (vitest):
- `ListWindow`: append dedups by id; `refreshWindow` limit rule; a stale
  response does not overwrite a newer one.
- `useLoadMore`: calls `loadMore` when the sentinel intersects and stops at
  `total`.
- Calendar range loader: the requested range is the visible grid, cached per
  key, cleared by `reload()`.

## 8. Decisions to record

Added to `docs/decisions.md` on implementation (the spec thread has drafted the
entry "Lists are paged on the server" there; amend it with anything the code
teaches):
- Lists are filtered, sorted, counted and paged on the server; the client
  holds a window, not the collection.
- Offset paging with id dedup, not keyset.
- Long lists load as you scroll, with a "Load more" button kept as the
  keyboard and screen-reader path.
- Message status sorts by a fixed pipeline rank.
- Trips are not paged (slim, all, client-sorted).
- The client sends its local date for anything "from today", keeping times
  wall-clock.

## 9. Order of work

1. Migration with the four indexes (independent, ship first).
2. `ListQuery` + DTOs + unit tests.
3. Mapper queries + integration tests (messages, bookings, range, trip
   aggregates, summary).
4. Controllers: list envelopes, slim rows, detail endpoints, `/api/summary`,
   OpenAPI regeneration.
5. `store.ts` windows, summary, detail loading; `navigation.ts` and
   `DetailSidebar` off the global arrays.
6. Messages and Bookings views with scroll loading; Calendar range loading;
   dialogs.
7. Remove the dead client-side helpers and their tests; CHANGELOG
   (breaking list response shape for API users).
