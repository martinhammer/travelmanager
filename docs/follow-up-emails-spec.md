# Apply follow-up emails — spec

Status: **implemented** (2027-01-02), roadmap #2; where the code settled or changed
something, a *Built:* note says so. Sections 1 and 10 describe the code before it.
Based on the
feature definition and mocks Martin approved that day. A later email about a booking
you already have becomes a **proposed update** on that booking; the user applies or
rejects it. Points this spec settled beyond the definition are marked *Spec:*. Nothing
is open.

## 1. Why

A follow-up email changes nothing today. `BookingService::applyExtraction`
reports a decisive match and drops what the email said; the message becomes
`related` and its notes say "Updates are not supported yet". A cancelled flight
stays on the calendar as if it were on. Since the UID cursor reads the whole
mailbox, there are many more of these emails.

Updates were left out on purpose: an extraction is a full replacement, not a
patch, and the old code wiped every field a follow-up left out. Three rules keep
that bug away, and everything below follows from them:

1. **A missing field means unknown, never removed.**
2. **A change to one leg changes only that leg.** Legs not mentioned stay.
3. **Passengers are added, never removed.**

## 2. Scope

In: proposals from sure matches (`matched_identifier`, `matched_itinerary`):
- cancellation of a booking, or of some legs;
- changed times, dates and places; reroutes;
- added or changed seat, coach, platform, terminal, gate, room, baggage;
- an added passenger; a name correction on the same ticket.

Also in: apply, reject, restore, one-step Undo, the places that point to a pending
update, backup format 3, and the new chips and labels of the Bookings and Messages
lists (§8.3, §8.5).

Out: applying without confirmation, bulk apply, a change of booking type, manual
editing, booking versions, notifications outside the app, external calendars (#5),
a backfill of old `related` emails, reinstating a cancelled booking, buttons to step
through everything that needs review (a roadmap item of its own).

Unchanged: a match that is not sure still stores a draft in a duplicate group.

## 3. Data

### 3.1 Table `travelmanager_updates` — one new migration

One row per email and booking. (The name is short because long table names are
refused by Nextcloud's schema checks on some versions.)

| Column | Type | Meaning |
|---|---|---|
| `id` | bigint, auto | |
| `user_id` | string 64, not null | |
| `booking_id` | bigint, not null | the booking it would change |
| `source_message_id` | string 255, not null | Message-ID of the email |
| `sent_at` | datetime, not null | the email's `messages.sent_at`; when it has none, the time the row is made |
| `extracted` | text, not null | JSON **list** of what the email said about this booking (§4.3) |
| `state` | string 32, default `pending` | `pending`, `applied`, `rejected` |
| `reason` | string 32, null | set only on a `rejected` row that **closed itself**: `replaced` (a newer email decided it) or `nothing_new` (the booking already says this) |
| `changes` | text, null | JSON list of changes with old and new value, written on apply: what Undo restores |
| `created_at`, `decided_at` | datetime | `decided_at` is set on apply and reject, and when a row closes itself |

Indexes: `tm_upd_user_booking` (`user_id`, `booking_id`, `state`) and
`tm_upd_user_message` (`user_id`, `source_message_id`).

New `Db/BookingUpdate` and `Db/BookingUpdateMapper`. Every query filters on
`user_id`.

**Who decides `state`.** `applied`, and `rejected` without a reason, are the user's
decisions. `pending`, and `rejected` with a reason, are worked out: an update the
user has not decided is `pending` while the planner finds something to change, and
closes itself when nothing is left. It is stored only so the server can filter and
count. §6.1 says when it is refreshed.

An email with nothing new for the booking (a check-in reminder) gets **no row**
(§6.2). `nothing_new` is for a proposal that had something, until an applied update
or an edit said the same.

### 3.2 `details`

- A segment gains **`cancelled`**: `true`, or absent. Nothing else is stored there.
- A flight segment may now carry **`seats`** (`[{passenger, seat}]`), the shape
  train and bus already use (§5.5).

No other column changes. `start_date`/`end_date` are recomputed from `details`
after apply and undo by the same rule extraction uses, and **cancelled legs still
count**. *Spec:* a cancelled booking keeps its dates, so a cancelled leg does
too, and the calendar draws the booking as it does today.

## 4. Extraction

### 4.1 Prompt (`promptTemplate`)

- Both segment schemas gain `"cancelled": "true only when the email says THIS leg
  is cancelled | null"`.
- Status rule: `cancelled` only when the **whole** booking is cancelled. When only
  some legs are, the status is `changed` and those legs have `cancelled: true`.
- Follow-up rule: an email that cancels, changes or adds to a booking often leaves
  things out. Return the booking with its identifiers and only what the email says.
  A date the email does not give is null, never guessed.
- When the email gives an old and a new value ("moved from 10:05 to 11:40"),
  return only the new one.
- "Give every segment a full date AND time" becomes "…whenever the email states
  them", so it does not contradict the follow-up rule.
- `departureLocal`, `pickup.local` and `checkIn.local` become `| null` in the schema.
- An offer to buy something (a seat, a bag, a hotel) is not part of the booking:
  leave it out.

*Built:* three more rules after trying a real rebooking, which came back with the year
2023 for "25 May" and a passenger called "your name".

- `buildPrompt` gives the day the email was received, and a date without a year is the
  first such date after the email was sent (for a forwarded one, the original).
- `YearGuard` puts right a year that is nowhere in the email, other than in the day it was
  sent (a ticket issued 24SEP25 for "25MAY"), and nowhere near that day, with a `corrected_year` issue. Not the booking's year: that may be a guess too.
- Placeholder names are removed from `passengers` and `guests`. On a flight an entry
  with nothing else in it goes too; a train or coach ticket may be for people unnamed.

### 4.2 Emails without dates

`parseAndValidate` drops a leg without `departureLocal` and a booking without its
first date. That rule stays for **creating** a booking. But "Your booking K7QX2M
is cancelled" or "Seat 14C on SK123" has no dates, so today it ends as `dropped`
and would never reach the matcher. *Spec:*

- `ExtractedBooking` gains **`followUpDetails`**: the normalised details with the
  undated legs kept, if they have a service number or both places. `details` is
  unchanged and stays the only thing `insertBooking` reads.
- A booking refused for its dates that has a usable identifier
  (`BookingMatcher::identifierSet` not empty) goes to a new list
  `ExtractionResult::$undated`, together with the issue it would have raised.
- `applyExtraction` gets that list too. A **decisive** match makes a proposal like
  any other. No match, or only a possible one, creates nothing. What the email then
  counts as depends on the status the model gave:
  - `cancelled` or `changed`: it is a follow-up that says too little to make a
    booking. It is not an issue. With nothing else in the email, the message gets the
    new status **`unmatched`**, shown as a rejected update (§6.5, §8.5), with a note
    naming the reference that matched nothing. There is no booking, so there is no
    row in `travelmanager_updates` either. (Martin, 2026-12-30: kept apart from No
    booking, which is mostly marketing, because Retry can still turn it into an
    update once the original has been read.)
  - otherwise: a booking the app could not read. The issue counts as dropped, exactly
    as today, so it still asks for attention.
- `AppliedExtraction` returns those issues, and `ExtractionResultHandler` works out
  `issueReasons`, the dropped count and the notes from them plus the result's own.

Without dates only rule 1 of the matcher can fire, so the matcher does not change.

*Built:* the pair of booking and issue is `Dto/UndatedBooking`. Its `details` are the
follow-up details, since the matcher reads names from them; it is never stored. A
possible match is named in the note, as "may be booking #12, but it is not certain".
The label, notice, muted row and Discarded filter for `unmatched` came with this step,
as the status exists from here on; `isDiscarded` and the filter still lack the rejected
updates of §6.5.

### 4.3 What is stored

`extracted` holds, per entry the email had for this booking: `status`,
`provider`, `bookingReference`, `confirmationNumber`, and `followUpDetails` as
`details`. No email text and no title.

`cancelled` on a segment is normalised to `true` or removed (`"true"` and `1`
count as true). An email that **creates** a booking with every leg cancelled
creates it with `status = cancelled`.

## 5. `Service/UpdatePlanner` — pure

No OCP types, no database, no clock, like `BookingMatcher`.

```php
plan(BookingState $current, list<ExtractedUpdate> $entries, ?string $sentAt,
     FieldAges $ages): UpdatePlan
apply(BookingState $current, UpdatePlan $plan): BookingState
undo(BookingState $current, list<UpdateChange> $changes): ?BookingState  // null: does not fit
```

- `BookingState`: type, status, provider, reference, confirmation number, details.
- `UpdatePlan`: `changes`, `replaced` (§5.7: shown, never written), `notes` (§5.6),
  `reason` (set when `changes` is empty) and `token`, a hash of `changes`.
- `UpdateChange`: `kind`, `path`, `before`, `after`. Kinds: `field`,
  `cancel_booking`, `cancel_leg`, `add_passenger`, `replace_legs`, `add_leg`.
  `path` addresses `details` as it is before this change set, e.g.
  `segments.1.departureLocal`, `passengers.0.name`, `segments.0-1` for a block.
- *Built:* one more kind, **`order_legs`** (path `segments`), comes with a change
  that puts the legs in another order. Without the old positions Undo and
  `FieldAges` could not find a leg again. It is bookkeeping: the card skips it. The
  card also skips paths ending in a timezone, and `segments.N.seats.M.passenger`
  when it has a `before`, which only follows a corrected name. Without one it says
  whose seat it is (§5.5), and that is shown.
- *Built:* Undo leaves a field that was missing before as not there, whether it had
  been null, empty or absent. Nothing reads those differently, and `LegLayout::same`
  compares them as equal.
- *Built:* `UpdatePlan::$legsNotPlaced` is true when the email gave a leg that pairs
  with nothing and says too little to add; §6.2 needs it for its note.
- Several entries for one booking are planned in turn, each on the result of the
  one before, and give one plan.
- The input is loose JSON from a model. The planner must accept any shape without
  throwing; what it cannot read, it ignores. Apply writes only the changed paths
  and keeps every other key as it was.

### 5.1 Cancellation

- `status: cancelled` proposes one change, `cancel_booking`, and nothing else from
  that entry. If the entry lists fewer legs than the booking has, `notes` says so
  ("The email mentions only 1 of 2 legs"), so a misread can be traced.
- If the email has several entries for the booking, a cancelled entry that lists
  legs means **those legs only**.
- `cancelled: true` on a paired leg proposes `cancel_leg`. If that would leave no
  leg standing, it is `cancel_booking` instead.
- *Spec:* nothing proposes the way back. An email that shows a cancelled booking
  or leg as normal does not reinstate it; it is too often a receipt or an old
  confirmation. Undo is the way back. A reroute may replace a cancelled leg.

### 5.2 Pairing legs

`samePlace(a, b)` answers **same, different or unknown**. Compare after folding
case and accents. An IATA code is a value of exactly three capitals, or three
capitals in brackets. Two codes decide. Otherwise compare the words, without
filler ("airport", "international", "station", "terminal 1"): one set inside the
other is same ("Oslo" and "OSLO GARDERMOEN"), anything else is different. A bare
code against a bare name is unknown.

Each step takes only legs still unpaired, and the nearest departure when several
fit. Cancelled legs take part.

1. Same service number, origin and destination not different.
2. Same calendar day, same origin and destination.
3. **Reroute blocks**, §5.3.
4. Same service number and same origin or same calendar day: the destination
   changed.

Service numbers are compared without spaces, and one without its carrier prefix
equals one with it ("123", "SK123"). An undated incoming leg can only use steps 1
and 4, and never starts a block or an added leg.

### 5.3 Reroutes

Look at runs of unpaired neighbouring legs in the booking and in the email. An
incoming run must connect: each leg starts where the last one ended. When a
booking run and an incoming run **start at the same place and end at the same
place**, propose `replace_legs`: the whole run out, the new legs in. Try the
shortest runs first, so an outward and a return that are both rerouted become two
blocks rather than one from Oslo to Oslo.

**Dates are not a condition.** A rerouted flight may leave or arrive on another
day. Dates only choose between two booking runs with the same ends: the nearest
departure. The new legs carry nothing over from the old ones, since a seat on the
old flight means nothing on the new one.

Example: OSL–BRU SK123, BRU–OSL SK124, and an email with OSL–CPH SK234 and
CPH–BRU SK345. The first leg becomes two; the return is untouched.

*Built:* a run of one leg for one leg, where either has no service number, is the
same service on another day. It is paired, not replaced, or the flight number and
seat the email left out would go.

**A cancelled leg does not take over a new service** (Martin, 2026-12-30). When the
booking's leg is cancelled, step 2 does not pair it with a leg of another number, and
the one-for-one rule above does not apply. Both become `replace_legs`, so what runs
instead is not cancelled. A leg with the same service number still pairs and is not
reinstated, and an email from before the cancellation is still replaced (§5.7).

*Spec:* an incoming leg that is still left over is proposed as `add_leg`, if it has a
service number or both places (*built:* a date alone would be added again by every
email that repeats it). No old
leg is removed because of it. Legs are put in departure order after any change.

### 5.4 Fields

| Compared, and proposed when different | Only filled when empty |
|---|---|
| leg: departure, arrival, origin, destination, service number, cabin or fare class, terminal, gate, platform, seats | carriers, retailer |
| car: pick-up and drop-off time and place, car type, driver name | supplier, rental company, features |
| stay: check-in, check-out, room type, board, number of rooms | property name, address |
| passenger: name (same ticket), ticket number (same name), baggage, loyalty number | |
| | provider, reference, confirmation number |

The right-hand column is worded differently from one email to the next, so
comparing it would propose noise. The title is never touched.

- **Text** is equal when it folds to the same words. When the email's words are all
  in the current value already, it repeats less and proposes nothing ("1 bag" when
  the booking says "1 bag 23 kg").
- **Places** change only on *different*, never on *unknown*.
- **Codes** (seat, gate, coach, service number, ticket) are compared without
  spaces and punctuation.
- **A time of exactly 00:00:00 may be a bare date** (`normalizeDate`). On the same
  day it proposes nothing, so a reminder never moves a departure to midnight. On
  another day it proposes the new day and keeps the stored time. A stored 00:00:00
  counts as "time not known" and may be filled.
- **Timezones** follow their time: written with it, or filled when empty, and never
  shown as a row of their own. *Built:* so a timezone by itself makes no proposal.

### 5.5 Passengers and seats

Pair a passenger in this order:
1. Same ticket number (digits only). A different name is then a **name
   correction**: `field` on `passengers.N.name`.
2. Same name, ignoring case, accents, word order and titles (Mr, Mrs, Ms, Miss,
   Mstr, Dr, ADT, CHD, INF, also glued on: `KARIMS`). Another ticket number is
   then a reissued ticket and is proposed.
3. *Spec:* one name contains the other (a middle name, or an initial), exactly one
   passenger fits, and the ticket numbers do not differ: the same person, no name
   change proposed.

Anyone else with at least two names is an `add_passenger`, with ticket, baggage and
loyalty number. A single name ("Dear Kari") that fits nobody is ignored. Guests of
a stay follow rules 2 and 3.

A corrected name on a **new** ticket number cannot be told from a second traveller
and is proposed as an added passenger; the user rejects it.

**Seats on flights.** A flight leg has one `seat`, and per-traveller emails name one
seat each. Plain comparison would propose replacing Ola's 12A with Kari's 12B.
*Spec:* when the email names exactly one passenger and the booking has others,
or gets one by this same update, the seat is written to `segments.N.seats` under
that passenger. An existing single `seat` moves into the list under the passenger
the booking had, if there was just one. Seats in `seats` are paired by passenger
with the name rules above; an entry without a name pairs with another without a
name, or with the only passenger. *Built:* a single seat of a booking with several
passengers moves into the list without a name. The move is two changes,
`segments.N.seat` to nothing and a new entry in `seats`, which the card shows as one
row, and it does not make the seat any newer (§5.7). A corrected passenger name is
corrected in `seats` too.

**A named seat that is a seat without a passenger (same seat and coach) fills in the
passenger** (Martin, 2026-12-30). It is a change like any other and the card shows it:
Seat 12A | — | Ola Nordmann. Without it, that traveller's next seat would be added
beside the old one. A coach the email leaves out does not count against the match.

### 5.6 Reference numbers

An identifier not in the booking's set fills whichever of the two fields is empty.
If both are taken, it is never written. The plan returns it in `notes` ("This email
also gives ABC123"), which go to the message's notes when the proposal is made, not
on the card. The matcher makes that rare, since a second unshared identifier on
both sides is only a possible duplicate.

### 5.7 The latest sent email wins

"Oldest" and "latest" always mean the email's sent date, not when it arrived. The
email a booking was created from counts as applied.

For each value, its **age** is the sent date of the email that last set it: the
newest applied update whose `changes` cover that path, else the email that created
the booking (`bookings.source_message_id`), else unknown. `FieldAges` works this
out by walking the applied updates back from the latest, moving leg positions
across `replace_legs` and `add_leg`.

A change is **replaced** when the email was sent before the age of the value it
would change. It goes to `UpdatePlan::$replaced` with that age, is shown on the card
struck through, and is never written. Equal dates and unknown ages replace nothing.
Specifically:
- Filling an empty value and adding a passenger are never replaced (but see the
  last point).
- Cancelling compares with the age of the booking's status, or of the leg.
- `replace_legs` compares with the newest age in the run.
- `add_leg` is replaced only after a newer **applied** update changed the set of
  legs; otherwise an old confirmation would bring a replaced leg back.
- *Spec:* on a cancelled booking, everything from an email sent before the
  cancellation is replaced, additions too. A retiming of a flight that was then
  cancelled is not a task.

When `changes` is empty, `reason` is `replaced` if anything was, else `nothing_new`.

Example: email A (sent 1 March: departure 11:00, seat 21A) and email B (sent
3 March: departure 12:00). Either order of applying ends at 12:00 in 21A:
- A then B: two ordinary updates.
- B then A: A's card shows 11:00 struck through, "Replaced by the 3 March email",
  and Apply changes only the seat. Had A said only 11:00, it would have closed
  itself as "Rejected · Replaced by a newer email" when B was applied.

**A follow-up read before the original** creates the booking, if it says enough
(§4.2). The original then becomes an update that, being older, can only fill in what
is missing.

## 6. Server flow — `Service/BookingUpdateService`

### 6.1 Rules for every write

- **Lock the booking first.** Each transaction below starts with a no-op update of
  the booking row, then reads it. That serialises two tabs, and a tab and the
  background job, on all three databases.
- **Refresh at the end.** `refresh(userId, bookingId)` re-plans every row of the
  booking that is `pending`, or `rejected` with a `reason`. With changes left it is
  `pending` and `reason` null; otherwise `rejected` with the plan's reason. A row
  the **user** rejected (`reason` null) is never touched. It runs in the same
  transaction after a proposal is created, applied, undone, rejected or reopened,
  after `updateBookingFields`, and per booking after an import. So applying one
  update can close another, and undoing it opens that one again.
- **State changes are conditional** (`UPDATE … WHERE id AND user_id AND state =`),
  as `claimQueued` is. No row changed means someone else decided: 400.

### 6.2 Creating — `BookingService::applyExtraction`

In its existing transaction:
1. Delete this message's rows that are not `applied`. This is what makes a **Retry**
   replace a pending proposal, and ask again about a rejected one. An applied row
   stays. A retry that fails deletes nothing.
2. Collect the decisive matches per booking, dated and undated together.
3. Per booking, plan. If the reason is `nothing_new`, make **no row**: the email just
   stays an "Existing booking". When the model said `changed`, or gave a leg that
   pairs with nothing, the message's notes add "This email reports a change that the
   app could not find." Otherwise insert one row and refresh, which closes it at
   once when everything in it is replaced.

A discarded or archived booking gets its proposal too; it is only not shown (§7).

`RelatedBooking`, `messages.related_booking_ids` and `messages.status` stay as they
are. `describeRelated` loses its "Updates are not supported yet" sentences and says
only what matched and why; the outcome is read from the table, because it changes
later. The activity log says how many updates were proposed.

*Spec:* retrying the email that **created** a booking matches that booking, so it
can propose what a better extraction finds. That is intended.

No backfill (D6). A Retry of an old follow-up is enough to turn it into a proposal,
as it matches the existing booking; deleting the booking first is not needed.

### 6.3 Apply, reject, reopen, undo

- **Apply** (`token` required): re-plan. A different token means the user saw
  something else: 400. Otherwise write the new state of the booking and
  `updated_at`, set the row `applied` with `changes` and `decided_at`, refresh.
  `id`, `trip_id`, `review_state`, `confirmed_at`, title and duplicate group stay,
  so a draft stays a draft. Strings go through `ColumnText::fit`.
- **Reject**: set `rejected`, `reason` null, `decided_at`.
- **Reopen** (what Restore in Messages calls), from `rejected` with `reason` null:
  clear `decided_at`; refresh decides whether it is pending or has nothing left. A
  row that closed itself is refused (400), as it would only close again; Undo of the
  newer update is what opens it.
- **Undo**: only the booking's latest `applied` row (`decided_at`, then `id`).
  `UpdatePlanner::undo` checks that each `after` is still what the booking holds; if
  not (the reference was edited since, say) 400. Otherwise put every `before` back,
  clear `changes` and return the row to pending. *Spec:* it waits for a decision
  again, rather than counting as rejected.

All four need a live booking (draft or confirmed), else 400. Confirm, Archive and
Discard on the booking never decide an update: a pending one is hidden while the
booking is put away and is back after Restore.

*Built:*
- `decided_at` is at least one second after that of the booking's last applied update:
  the column holds whole seconds, and the row id says nothing about which of two was
  applied last.
- `withdraw()` (6.2 step 1) is the first statement of `applyExtraction`, so that SQLite
  takes its write lock there. `propose()` locks the bookings in order of their id, and
  plans from the stored JSON, as every later plan is.
- Refusals are an `UpdateRefusedException`, whose message the API passes on. It is no
  plain `RuntimeException`, so that a fault inside never reaches the user as a reason.
- `ExtractionService::span()` gives the dates of a booking for extraction, apply and
  undo alike.
- `messages.sent_at` is now stored in UTC. It held the sender's own wall clock, so two
  emails from different time zones could be taken in the wrong order.
- For a **forwarded** email, "sent" is the date of the original (`ForwardedMail`), for
  updates and for a date without a year alike; `messages.sent_at` stays the date it
  arrived, which is what Messages lists. A reply that quotes an older email goes by its
  own date. Headers in English, with English or ISO dates; anything else goes by the
  date of arrival. When the text of the email that created the booking is gone (a
  backup without email text), its age is unknown, which replaces nothing.

### 6.4 Where rows are deleted

`BookingService::purge` (that booking's rows, same transaction),
`MaintenanceService::wipeUserData`, and a replace import. Discarding a message or a
booking deletes nothing.

### 6.5 A rejected update puts its email in Discarded

This is **derived, never written** to `messages.discarded`, so undoing or reopening
an update needs no second write. An email counts as discarded when

- `messages.discarded` is true, or
- its status is `related`, it has a `rejected` update and no `pending` or `applied`
  one, or
- its status is `unmatched`: a follow-up whose booking was not found (§4.2). A Retry
  takes it out again by changing the status.

An email about two bookings therefore stays until both updates are rejected. An
email that also created a booking (`processed`) is never moved.

## 7. API

All OCS, `#[NoAdminRequired]`, scoped to the user, with OpenAPI annotations. New
`UpdateController`:

| Route | Does |
|---|---|
| `POST /api/updates/{id}/apply` `{token}` | 200 booking; 404; 400 with a message when refused |
| `POST /api/updates/{id}/reject` | same |
| `POST /api/updates/{id}/reopen` | same |
| `POST /api/updates/{id}/undo` | same |

A refusal is a 400 with a sentence for the user, as Retry's is: `refusalMessage`
shows the message of a 400 and nothing else.

**Bookings**
- `GET /api/bookings/{id}` gains `updates`: pending by `sent_at` then `id`, then the
  decided ones by `sent_at`, newest first. For a discarded or archived booking the
  pending ones are left out. Type `TravelManagerBookingUpdate`: `{id, bookingId,
  state, reason, sentAt, decidedAt, message: {id, subject} | null, canUndo, plan:
  {changes, replaced, token} | null}`, with `plan` only while pending. Changes carry
  slugs and raw values; the client words them. A replaced change also has
  `replacedAt`, the sent date of the email that set the current value.
- The source message in the same response gains `sentAt`.
- `GET /api/bookings`: rows gain **`hasPendingUpdate`**, in `summaryQuery` like
  `has_possible_duplicate`: the booking is live and an EXISTS on a `pending` row.
- Filters in `ListQuery::BOOKING_FILTERS`, each a server-side rule in
  `BookingMapper::applyFilters`:

  | Filter | Rule |
  |---|---|
  | `review` | live, and a draft, or `hasPossibleDuplicate`, or `hasPendingUpdate` |
  | `settled` | confirmed, and neither of those two |
  | `put_away` | archived or discarded |

  With `all` these are the four chips; every booking is in exactly one of the three.
  `visible` stays for the calendar. `draft`, `confirmed`, `discarded`, `archived`
  and `duplicates` go once nothing uses them.

**Messages**
- Filters, each email in exactly one: `waiting` (queued, processing), `attention`
  (failed, dropped), **`bookings`** (processed, related), `no_booking`, `discarded`.
  All but `waiting` and `discarded` leave out discarded emails, by the rule of §6.5.
  The single-status filters no chip uses any more go.
- Rows gain **`updateState`** for `related` emails: the first of `pending`,
  `applied`, `rejected` that it has, else null. A pending update on a booking that is
  put away gives null. Read with one query for the page's Message-IDs, not a
  subquery per row. Rows also gain **`canRestore`**: the flag is set, or it has an
  update the user rejected on a live booking.
- `GET /api/messages/{id}` gains `updates`, the same type without a plan.

**Summary**
- `GET /api/summary`: **`bookingsToReview`** (the `review` count) replaces
  `draftBookings` and `possibleDuplicates`. `messagesNeedingAttention` is unchanged.

*Built:*
- `updateState` is null too when one update was rejected and another waits on a
  booking that is put away, since the email is then not under Discarded.
- The message's `updates` leave out what the booking's do: a pending one on a booking
  that is put away, or with nothing in it.
- `order_legs` is never in a plan as sent: it is bookkeeping for Undo.
- The source message already had `sentAt`. For a forwarded email that is when it
  arrived, while an update's `sentAt` is when the original was sent (§6.3).

`GET` never writes. If a planner change after an app upgrade leaves a `pending` row
with nothing in it, the detail endpoint leaves it out; the next write corrects it.

## 8. Frontend

Follow the mocks ("Apply follow-up emails: mocks"). Only existing styles. Amber
(`tm-badge-warning`, `--color-warning-text`) is for a pending update only; every
other new lozenge is a grey `tm-badge`. The icon is **`EmailEditOutline`**, not
`Update`, whose circular arrow reads as Refresh.

### 8.1 Booking sidebar: the card

New `UpdateCard.vue`, first in the panel above the fields, only while an update is
pending. It is a **neutral box**, after Mail's invitation box (`Imip.vue`): 2px
border in the normal border colour, large radius, no fill. Not an `NcNoteCard`.

From top to bottom:
1. Icon and heading **Proposed update**.
2. "From “subject”, received {date}." The subject is a link (`openLinked`).
3. A table **Field / Now / Proposed**, one row per change.
4. "Fields this email doesn’t mention stay as they are." Always this line.
5. **Apply update** (primary), then **Reject** (error variant, as Discard).

The table is the same for every kind of change. No sentences, no special buttons.
The old value is struck through and muted, the new one bold. Now is "—" when the
value is new.

| Change | Field | Now | Proposed |
|---|---|---|---|
| field | Seat | 14C | 21A |
| `cancel_booking` | Status | Confirmed | Cancelled |
| `cancel_leg` | KLM KL 1235 status | Scheduled | Cancelled |
| `add_passenger` | Passengers | — | the passenger, worded as in the fields below |
| `add_leg` | Flight (new leg) | — | SAS SK 345 Copenhagen → Brussels, 2027-03-14 09:15 – 10:40 |
| replaced (§5.7) | Arrival | 14:30, plain | 13:20 struck through, below it in small grey "Replaced by the {date} email" |

- `replace_legs`: the old and new legs are paired in order and shown as field rows,
  only the fields that differ. New legs beyond that are "Flight (new leg)" rows; old
  ones beyond it are "Flight (removed leg)" with "—" as Proposed. Train and bus use
  their own word.
- *Spec:* rows follow the order of the fields below the card. In a booking with
  several legs a leg row names its leg ("KLM KL 1235 departure"), unless a Flight row
  for that leg stands right above it.
- When the panel is narrower than about 420px (a container query), the field name
  sits on its own small grey line above Now and Proposed side by side. It stays a
  real table for screen readers.

**Several pending:** "‹ 1 of 2 ›" on the heading line, which never wraps; an arrow at
the end is disabled. Oldest first. The card opens on the oldest, or on the update of
the email you came from: `navigate` puts that message's id in `history.state` next
to `fromLabel`, so it survives Back.

The buttons use the panel's `acting` guard, disabled from the click until the
request returns. On a refusal, show the message and `reload()`. The booking's own
**Actions** are unchanged and independent of the card.

*Built:*
- `updateRows` words a leg with the panel's own field functions, as it is and as it
  would be, and keeps what differs. So the card and the fields below cannot drift.
- A timezone that changes without its time is applied but has no row (§5.4).
- A seat that moves onto the list only because a second traveller got one has no row.
- A field a type does not usually show (a platform on a flight) does get one: what is
  applied has to be seen.
- After Apply or Reject the card goes on to the next pending update.
- The card measures its own width, a little less than the panel's, and folds below
  400px. The table spells out its ARIA roles, which the folded layout would lose.

### 8.2 Booking sidebar: Related and fields

There is no History section. In **Related**, after the Trip row (one line, as today):
- "Source email" is renamed **Message**.
- Each update adds a row with an **Update** lozenge, amber while pending, else grey,
  in the order the API gives.
- Email rows have two lines: the subject, cut with an ellipsis, then in small grey
  the sent date in the user's locale and the state: "Pending", "Applied", "Rejected",
  "Rejected · Replaced by a newer email", "Rejected · Nothing new". The Message row
  has only the date.
- A row opens the email in Messages, as today. **Undo** stands beside the row where
  `canUndo`. Its toast says the update is waiting for you again.

`BookingDetails.vue` strikes a cancelled leg through and labels it Cancelled.
`flightSegmentFields` shows `seats` through `seatLines` when there are any.

### 8.3 Bookings list and navigation

- Chips: **All · To review · Confirmed · Archived & discarded** (`all`, `review`,
  `settled`, `put_away`), in place of today's six. The type chips stay.
  `passesReviewFilter` follows, and takes `hasPendingUpdate` too.
- The update icon beside the title, next to the duplicate icon and built like it, in
  the warning colour, titled "Update to review".
- The Bookings counter is `bookingsToReview`, the same number as the chip lists, so a
  draft with an update counts once. Tooltip: "{n} bookings to review, of {total}".

### 8.4 Calendar

- **The bars look exactly as they do today**, cancelled bookings and legs included.
  Only a bar's tooltip and `aria-label` (`description`) gain "Update pending" after
  the review state: "KL1234 AMS–LIS · Flight · Confirmed · Update pending ·
  2027-01-03". `CalendarItem` gains `update`, from the row's `hasPendingUpdate`.
- The month summary gains a button "{n} update(s)", counting bookings and opening the
  earliest (`firstUpdate`, over the shared `earliest`), after the drafts button.
- The drafts button drops "to review": "{n} draft(s)".

### 8.5 Messages list

- Chips: **All · Waiting · Problems · Bookings · No booking · Discarded**.
- Status labels: `processed` becomes **New booking**, `dropped` becomes **Invalid**.
- For a `related` email with an `updateState`, one lozenge replaces "Existing
  booking": **Update pending** (amber), **Update applied**, **Update rejected**. The
  sidebar's Status field still says Existing booking.
- An `unmatched` email also shows **Update rejected** in the list, muted and under
  Discarded like the others. The sidebar's Status field says "Update rejected ·
  Booking not found", since there is no "Relates to" row to carry the reason. It has
  **Retry**, which helps once the original has been read, and no Discard or Restore.
- **Discard** is offered on Problems and on No booking emails. New pure
  `isDiscardable` (failed, dropped, no_booking) for the button; `unresolved` keeps
  deciding the amber. `isDiscarded` is the rule of §6.5 on `discarded`, `status` and
  `updateState`, and drives the muted row, the Discarded lozenge and
  `passesMessageFilter`. The first lozenge still shows where the email came from.
- **Restore** shows on a discarded row where `canRestore`. It clears the flag if set,
  and reopens each update the user rejected. That is the way back from Reject; there
  is no "Review again" button. *Spec:* a row whose update closed itself has no
  Restore, because there is nothing left to review.
- The Messages counter keeps counting Problems.

*Built:* Restore is one request, `DELETE /api/messages/{id}/discard`, which now also
reopens the rejected updates. When none of them has anything left to change, it is
refused with a sentence, and the row stays under Discarded without a Restore.

### 8.6 Message sidebar, notices, trips

- A "Relates to" row gets a second, grey line with the update's state: "Update
  pending", "Update applied · {decided date}", "Update rejected", "Update rejected ·
  Replaced by a newer email" (or "· Nothing new"). No line when there is no update.
  The row opens the booking, on that email's update. There is no Update box here.
- `outcomeNotice` for `unmatched`: "This email changes a booking the app does not
  have. If the original email is read later, retry this one."
- `outcomeNotice` for `related` says only "This email is about a booking you already
  have." The discarded notice drops "so it no longer counts as needing attention",
  as a No booking email never did.
- Trips do not change.

Wording stays in `labels.ts`; choosing which text applies goes in a pure
**`src/updates.ts`**: the table rows, the state line, which update to open on.

## 9. Backup format 3

`BackupFormat::VERSION = 3`, new section `updates`: every column of §3.1 except
`user_id`, with the booking id as in the file. Files of version 1 and 2 import with
no updates.

Validate on parse: known `state` and `reason`, `extracted` and `changes` are lists
within `DETAILS_BYTES`, dates valid, `MAX_ROWS`.

Import a row only when its booking is **inserted** by this import. When an existing
booking wins, its own updates win too: the file's old values may not fit it, and
Undo would restore the wrong thing. The skipped rows are counted in the report. Then
refresh each inserted booking. A segment's `cancelled` flag travels in `details`.
`BackupFormat::MESSAGE_STATUSES` gains `unmatched`.

*Built:* the report's three counts gain `updates`; the skipped rows are the
difference between the file's and the imported ones, and get no line each, as their
booking is listed. An update whose booking is not in the file refuses the file, as a
missing trip does, so an export leaves such a row out. The refresh after an import
comes from `BookingUpdateService`.

## 10. Code and docs to change

New: migration, `Db/BookingUpdate`, `Db/BookingUpdateMapper`,
`Service/UpdatePlanner` with its DTOs, `Service/FieldAges`,
`Service/BookingUpdateService`, `Controller/UpdateController`, `src/updates.ts`,
`src/UpdateCard.vue`.

Changed: `ProcessedMessage` (status `unmatched`), `ExtractionService`,
`ExtractionResultHandler`, `BookingService`,
`BookingMapper`, `ProcessedMessageMapper`, `ListQuery`, the summary DTOs,
`ResponseDefinitions`, the three controllers, `MaintenanceService`,
`BackupFormat`/`BackupService`/`BackupImportPlanner`, and the frontend files in §8.
`BookingMatcher` keeps its rules; share its folding helpers rather than copy them.

Docs, in the same change:
- **`CLAUDE.md`**: replace the invariant "One message = one booking…" with:
  > - **The first email creates a booking; a later sure match proposes an update,
  >   which only the user applies** (`UpdatePlanner`). Missing means unknown, legs
  >   not mentioned stay, passengers are only added.
- `docs/architecture.md`: the new table; `status` is set from the email that created
  the booking, and later only by an update the user applies; the "Possible
  duplicates" chip is now To review.
- `.claude/rules/`: `extraction.md` (undated entries, `cancelled`), `calendar.md`
  (tooltip, updates button), `grid.md` (the chips and the discarded rule),
  `navigation.md` (the counter, `history.state`), `frontend.md` (the new files).
- `CHANGELOG.md`, including the renamed labels and chips; `docs/backlog.md`: move the
  next step on.
- `docs/decisions.md` has the entries already, marked "not built yet": "A later email
  proposes an update", "The lists' chips are what you have to do", and notes in the
  passages they change. Remove the marks and amend with what the code teaches.

## 11. Tests

All names, references and ticket numbers in fixtures are **made up**. Never commit
text from a real email.

**The per-traveller pair** (after two real airline emails, anonymised). Same
sender and subject `Travel documents K7QX2M`, one PDF each:

| | Email 1 | Email 2 |
|---|---|---|
| Passenger | `Nordmann Ola Mr (ADT)` | `Nordmann Kari Ms (ADT)` |
| Ticket number | `000 1234567001` | `000 1234567002` |
| Loyalty number | `900000001` | `900000002` |

Both: reference K7QX2M; OSLO GARDERMOEN → NICE COTE D'AZUR, XY1001, 10 Apr 2027
09:00–12:10; back XY1002, 17 Apr 2027 13:00–16:15; "Small underseat cabin bag: 1PC".

- `BookingMatcherTest`: the pair is decisive on the reference. With a ticket number
  in `confirmation_number` on both, it is only possible, which is why the prompt
  keeps ticket numbers on the passenger.
- `UpdatePlannerTest`:
  - the pair: exactly one `add_passenger` with ticket, baggage and loyalty number;
    no leg changes. With seats 12A and 12B, both are kept, by name;
  - the same email twice: nothing;
  - name correction: same ticket, "Nordman Ola" → "Nordmann Ola": one name change.
    On a new ticket: an added passenger;
  - reroute: §5.3's example arriving a day later: one block, return untouched. Also
    outward and return both rerouted; two legs into one; two journeys with the same
    ends, nearest departure; first new leg keeping the old flight number;
  - out of order: §5.7's A and B in both orders end in the same booking, and A's
    replaced time carries B's date; an A with nothing else closes; an original after
    the follow-up only fills in; an old confirmation after an applied reroute; a
    retiming sent before an applied cancellation;
  - one leg of two retimed; one leg cancelled; every leg cancelled; whole
    cancellation without dates; seat email with a flight number only;
  - fields left out remove nothing: every field of every type absent in turn;
  - bare dates, same day and other day; "Oslo (OSL)" against "OSLO GARDERMOEN"
    and "OSL"; baggage wording;
  - references: fill, never overwrite;
  - `undo(apply(x)) == x` for every case above;
  - malformed details of every kind never throw.
- `ExtractionServiceTest`: undated with and without an identifier; `followUpDetails`
  keeps undated legs while `details` does not; `cancelled` normalised.
- `BookingServiceTest`, `BookingUpdateServiceTest`: one row per booking, none when
  nothing is new; retry against pending, rejected and applied; undated with no match
  is `unmatched` for a follow-up and Invalid otherwise, and a retry after the
  original was read proposes the update; wrong token; double apply; a
  draft stays a draft; undo only the latest; refresh closes and reopens, but never
  reopens what the user rejected; reopening a self-closed row refused; purge, wipe;
  user isolation.
- `tests/integration/Db`, on all three databases, with a second user:
  - bookings: `hasPendingUpdate`; `review`, `settled` and `put_away` are disjoint and
    add up to `all`; a draft with an update and a duplicate counts once;
  - messages: the five buckets are disjoint and add up to `all`; a rejected update
    moves its email to `discarded`, one of two does not, a `processed` email never;
    `unmatched` is only in `discarded`.
- `BackupServiceTest`: `testAnExportCoversEveryColumn` covers the table; round trip
  with ids remapped; versions 1 and 2; rows for existing bookings skipped.
- Frontend: `updates.spec.ts` (rows for each kind in §8.1, state lines, which update
  opens), and the filter, `isDiscarded`, label, bar description, `monthSummary` and
  `firstUpdate` cases. Client and server filter rules use the same cases.

There is no real cancellation or change email to test the prompt against yet. The
first one that arrives should be anonymised and added.

## 12. Settled last (Martin, 2026-12-30)

1. **Sales offers** are left out by the prompt (§4.1). Without that rule an offer to
   add baggage could produce a wrong proposal.
2. **Trip dates:** the card does not say when an update moves the booking outside its
   trip's dates. The dates shown for a trip are derived from its bookings, so they
   follow.

## 13. Order of work

1. The parts that stand on their own: chips and buckets, status labels, "Message",
   the drafts button, Discard on No booking, the To review counter. Here `review` is
   drafts and possible duplicates.
2. `UpdatePlanner`, `FieldAges` and tests. No behaviour changes yet.
3. Migration, entity, mapper; cleanup in purge and wipe; backup format 3.
4. Extraction: undated entries, `cancelled`, prompt.
5. `BookingUpdateService`, creation in `applyExtraction`, `UpdateController`.
6. Read side: pending updates in the filters and summary, detail endpoints, OpenAPI.
7. Booking sidebar: card and Related.
8. Lists, calendar, message sidebar, Restore.
9. Docs (§10).
