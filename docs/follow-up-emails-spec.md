# Apply follow-up emails — spec

Status: **DRAFT, ON HOLD — do not build** (2026-12-24), roadmap #2. Martin is still
reviewing the mocks, and the outcome will be folded in here before this is ready.
Based on the feature definition and mocks as they stood that day. A later email about a booking
you already have becomes a **proposed update** on that booking; the user applies
or rejects it. Points this spec settled beyond the definition are marked *Spec:*,
and the two still open are in §12.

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

Also in: apply, reject, review again, one-step Undo, History, the places that
point to a pending update, backup format 3.

Out: applying without confirmation, bulk apply, a change of booking type, manual
editing, booking versions, notifications outside the app, external calendars (#5),
a backfill of old `related` emails, reinstating a cancelled booking.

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
| `state` | string 32, default `pending` | `pending`, `applied`, `rejected`, `up_to_date` |
| `reason` | string 32, null | why it is `up_to_date`: `nothing_new`, `older`, `change_not_found` |
| `changes` | text, null | JSON list of changes with old and new value: written on apply (what Undo restores) and on reject (what History shows) |
| `created_at`, `decided_at` | datetime | `decided_at` is set on apply and reject |

Indexes: `tm_upd_user_booking` (`user_id`, `booking_id`, `state`) and
`tm_upd_user_message` (`user_id`, `source_message_id`).

New `Db/BookingUpdate` and `Db/BookingUpdateMapper`. Every query filters on
`user_id`.

**What `state` means.** `applied` and `rejected` are user decisions.
`pending` and `up_to_date` are worked out: a proposal the user has not decided is
`pending` if the planner finds something to change, otherwise `up_to_date`. It is
stored only so the server can filter and count. §6.1 says when it is refreshed.

### 3.2 `details`

- A segment gains **`cancelled`**: `true`, or absent. Nothing else is stored there.
- A flight segment may now carry **`seats`** (`[{passenger, seat}]`), the shape
  train and bus already use (§5.5).

No other column changes. `start_date`/`end_date` are recomputed from `details`
after apply and undo by the same rule extraction uses, and **cancelled legs still
count**. *Spec:* a cancelled booking keeps its dates, so a cancelled leg does
too; without them the calendar's range query would not return the booking and the
struck-through bar could not be drawn.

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
- Sales offers: open, see §12.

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
  any other. No match, or only a possible one, creates nothing: the issue counts as
  dropped, exactly as today. `AppliedExtraction` returns those issues, and
  `ExtractionResultHandler` works out `issueReasons`, the dropped count and the
  notes from them plus the result's own.

Without dates only rule 1 of the matcher can fire, so the matcher does not change.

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
- `UpdatePlan`: `changes`, `info` (§5.6), `reason` (set when `changes` is empty)
  and `token`, a hash of the changes.
- `UpdateChange`: `kind`, `path`, `before`, `after`. Kinds: `field`,
  `cancel_booking`, `cancel_leg`, `add_passenger`, `replace_legs`, `add_leg`.
  `path` addresses `details` as it is before this change set, e.g.
  `segments.1.departureLocal`, `passengers.0.name`, `segments.0-1` for a block.
- Several entries for one booking are planned in turn, each on the result of the
  one before, and give one plan.
- The input is loose JSON from a model. The planner must accept any shape without
  throwing; what it cannot read, it ignores. Apply writes only the changed paths
  and keeps every other key as it was.

### 5.1 Cancellation

- `status: cancelled` proposes one change, `cancel_booking`, and nothing else from
  that entry. If the entry lists fewer legs than the booking has, the card says so
  ("The email mentions only 1 of 2 legs"), so a misread is noticed.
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

*Spec:* an incoming leg that is still left over is proposed as `add_leg`. No old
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
  shown as a row of their own.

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
name, or with the only passenger.

### 5.6 Reference numbers

An identifier not in the booking's set fills whichever of the two fields is empty.
If both are taken, it goes to `info` ("This email also gives ABC123") and is never
written. The matcher makes that rare, since a second unshared identifier on both
sides is only a possible duplicate.

### 5.7 The latest sent email wins

"Oldest" and "latest" always mean the email's sent date, not when it arrived.

For each value, its **age** is the sent date of the email that last set it: the
newest applied update whose `changes` cover that path, else the email that created
the booking (`bookings.source_message_id`), else unknown. `FieldAges` works this
out by walking the applied updates back from the latest, moving leg positions
across `replace_legs` and `add_leg`.

A change is **withheld** when the email was sent before the age of the value it
would replace. Equal dates and unknown ages withhold nothing. Specifically:
- Filling an empty value and adding a passenger are never withheld (but see the
  last point).
- Cancelling compares with the age of the booking's status, or of the leg.
- `replace_legs` compares with the newest age in the run.
- `add_leg` is withheld only after a newer **applied** update changed the set of
  legs; otherwise an old confirmation would bring a replaced leg back.
- *Spec:* on a cancelled booking, everything from an email sent before the
  cancellation is withheld, additions too. A retiming of a flight that was then
  cancelled is not a task.

When no change is left, `reason` is `older` if anything was withheld, else
`change_not_found` if the model said `changed`, else `nothing_new`.

Example: change A (sent 1 March, departure 11:00) and change B (sent 3 March,
12:00) arrive as B, A. The card shows A first. If the user applies B first, A
closes as "older than an applied update".

## 6. Server flow — `Service/BookingUpdateService`

### 6.1 Rules for every write

- **Lock the booking first.** Each transaction below starts with a no-op update of
  the booking row, then reads it. That serialises two tabs, and a tab and the
  background job, on all three databases.
- **Refresh at the end.** `refresh(userId, bookingId)` re-plans every `pending`
  and `up_to_date` row of the booking and stores `state` and `reason`. It runs in
  the same transaction after a proposal is created, applied, undone, rejected or
  reviewed again, after `updateBookingFields`, and per booking after an import.
  So applying one update can close another, and undoing it opens that one again.
- **State changes are conditional** (`UPDATE … WHERE id AND user_id AND state =`),
  as `claimQueued` is. No row changed means someone else decided: 400.

### 6.2 Creating — `BookingService::applyExtraction`

In its existing transaction:
1. Delete this message's rows that are not `applied`. This is what makes a **Retry**
   replace a pending proposal, and ask again about a rejected one. An applied row
   stays in History. A retry that fails deletes nothing.
2. Collect the decisive matches per booking, dated and undated together.
3. Per booking, insert one row and refresh.

A discarded or archived booking gets its proposal too; it is only not shown (§7).

`RelatedBooking`, `messages.related_booking_ids` and `messages.status` stay as they
are. `describeRelated` loses its "Updates are not supported yet" sentences and says
only what matched and why; the outcome is read from the table, because it changes
later. The activity log says how many updates were proposed.

*Spec:* retrying the email that **created** a booking matches that booking, so it
can propose what a better extraction finds. That is intended.

No backfill (D6). A Retry of an old follow-up is enough to turn it into a proposal,
as it matches the existing booking; deleting the booking first is not needed.

### 6.3 Apply, reject, review again, undo

- **Apply** (`token` required): re-plan. A different token means the user saw
  something else: 400. Otherwise write the new state of the booking and
  `updated_at`, set the row `applied` with `changes` and `decided_at`, refresh.
  `id`, `trip_id`, `review_state`, `confirmed_at`, title and duplicate group stay.
  Strings go through `ColumnText::fit`.
- **Reject**: store the current plan in `changes`, set `rejected`.
- **Review again** (from `rejected`): clear `changes` and `decided_at`; refresh
  decides between `pending` and `up_to_date`.
- **Undo**: only the booking's latest `applied` row (`decided_at`, then `id`).
  `UpdatePlanner::undo` checks that each `after` is still what the booking holds; if
  not (the reference was edited since, say) 400. Otherwise put every `before` back
  and return the row to pending. *Spec:* it waits for a decision again, rather than
  counting as rejected.

Apply and Undo need a live booking (not discarded or archived), else 400.

### 6.4 Where rows are deleted

`BookingService::purge` (that booking's rows, same transaction),
`MaintenanceService::wipeUserData`, and a replace import. Discarding a message or a
booking deletes nothing.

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

Existing endpoints:
- `GET /api/bookings/{id}` gains `updates` (pending, by `sent_at` then `id`) and
  `history` (applied and rejected, by `decided_at`, newest first). For a discarded
  or archived booking `updates` is empty. Type `TravelManagerBookingUpdate`:
  `{id, bookingId, state, reason, sentAt, decidedAt, message: {id, subject} | null,
  changes, info, token, canUndo}`. Changes carry slugs and raw values; the client
  words them.
- `GET /api/bookings`: filter **`updates`**; rows gain **`hasPendingUpdate`**, in
  `summaryQuery` like `has_possible_duplicate`: the booking is live and an EXISTS on
  a `pending` row.
- `GET /api/messages`: filter **`updates`** (an EXISTS on `pending`, `applied` or
  `rejected`); rows gain **`updateState`**: `pending`, `applied`, `rejected`,
  `up_to_date` or null, the first in that order when there are several. Read with
  one query for the page's Message-IDs, not a subquery per row. A pending row on a
  booking that is not live counts for neither the filter nor `updateState`.
- `GET /api/messages/{id}` gains `updates`, the same type without a plan for
  `up_to_date` rows.
- `GET /api/summary` gains **`bookingsWithUpdates`**: live bookings with a pending
  update.

`GET` never writes. If a planner change after an app upgrade leaves a `pending` row
with nothing in it, the detail endpoint leaves it out; the next write corrects it.

## 8. Frontend

Follow the mocks ("Apply follow-up emails: mocks"). Amber means "this wants
something from you", with `--color-warning-text`, never `--color-warning`, for
text and icons.

### 8.1 Booking sidebar

New `UpdateCard.vue`, first in the panel above the fields:
- Heading **Proposed update**, then From "subject" (a link, `openLinked`) and date.
- A table Field / Now / Proposed, one row per change, old value struck through,
  "none" when empty. Leg fields are grouped under the leg's `segmentLabel`.
- Hint: "Fields this email doesn't mention stay as they are."
- **Apply update** (primary) and **Reject**.

Variants:
- `cancel_booking`: "This email says the booking was cancelled." and the status
  row; button **Mark as cancelled**.
- `cancel_leg`: a row per leg, Scheduled → Cancelled or No change, and "Only the
  return leg is cancelled, so the booking stays active", naming the leg.
- Only `add_passenger`: the existing passengers muted, the added one marked New;
  button **Add passenger**.
- `replace_legs`: old legs struck through, new ones bold, others as they are.
- Several pending: "1 of 2" with a next button, oldest first, and a hint naming the
  next email's date and any field both change.

**History**, after Related and before Actions: applied and rejected updates with a
lozenge, a short text from `changes`, the email and the date. **Undo** where
`canUndo`.

The buttons use the panel's `acting` guard, disabled from the click until the
request returns. On a refusal, show the message and `reload()`. Undo's toast says the
update is waiting for review again.

`BookingDetails.vue` strikes a cancelled leg through and labels it Cancelled.
`flightSegmentFields` shows `seats` through `seatLines` when there are any.

### 8.2 Lists, calendar, navigation

- **Bookings**: an update icon (`Update`) beside the title next to the duplicate
  icon, titled "Has an update to review"; chip **Updates to review** with the count
  from the summary, after Drafts. `passesReviewFilter` takes the new filter.
- **Calendar**: `CalendarItem` gains `update` and `cancelled`. A bar with a pending
  update gets the update icon and an amber outline; a draft keeps its dashes, in
  amber. Its `aria-label` says "update to review". Summary button
  "{n} update(s) to review", counting bookings and opening the first
  (`firstUpdate`, over the shared `earliest`). The bar of a cancelled booking, or of
  a cancelled leg, is muted and struck through with a Cancelled lozenge, and named
  so in its `aria-label`. Below 640px the lozenge goes, the rest stays. Nothing
  moves or changes until an update is applied.
- **Navigation**: the Bookings counter is `draftBookings + bookingsWithUpdates`. A
  draft with an update counts twice, as it is two things to do. Label: "3 drafts and
  2 updates to review, of 48 bookings", leaving out a part that is zero.
- **Messages list**: a second lozenge after the status: **Update pending** (amber),
  **Applied**, **Rejected**. For `up_to_date` on a `related` row, plain text
  "Nothing new". New chip **Updates** after Related. `passesMessageFilter` follows.
- **Trips**: no change.

### 8.3 Message sidebar and notices

Under "Relates to", an **Update** box per proposal:

| State | Text | Action |
|---|---|---|
| pending | This email proposes cancelling the booking / N changes. It is waiting for you. | Review in booking |
| applied | Applied on 21 Dec. | Open booking |
| rejected | Rejected on 21 Dec. | Review again (reopens it, then opens the booking) |
| `nothing_new` | Nothing new: this email repeats what the booking already says. | Open booking |
| `older` | Older than an update you already have. | Open booking |
| `change_not_found` | This email reports a change that the app could not find. Open it and check. | Open booking |
| pending, booking put away | Kept: the booking is discarded or archived. Restore it to review the update. | Open booking |

`older` can also be against the email that created the booking, hence the wording.

`outcomeNotice` for `related` says "This email is about a booking you already have."
followed by the outcome above. With no proposal (stored before this version):
"Retry it to check for an update."

Wording stays in `labels.ts`; choosing which text applies goes in a pure
**`src/updates.ts`**: change rows, history text, next-update hint.

## 9. Backup format 3

`BackupFormat::VERSION = 3`, new section `updates`: every column of §3.1 except
`user_id`, with the booking id as in the file. Files of version 1 and 2 import with
no updates.

Validate on parse: known `state` and `reason`, `extracted` and `changes` are lists
within `DETAILS_BYTES`, dates valid, `MAX_ROWS`.

Import a row only when its booking is **inserted** by this import. When an existing
booking wins, its own history wins too: the file's old values may not fit it, and
Undo would restore the wrong thing. The skipped rows are counted in the report. Then
refresh each inserted booking. A segment's `cancelled` flag travels in `details`.

## 10. Code and docs to change

New: migration, `Db/BookingUpdate`, `Db/BookingUpdateMapper`,
`Service/UpdatePlanner` with its DTOs, `Service/FieldAges`,
`Service/BookingUpdateService`, `Controller/UpdateController`, `src/updates.ts`,
`src/UpdateCard.vue`.

Changed: `ExtractionService`, `ExtractionResultHandler`, `BookingService`,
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
  the booking, and later only by an update the user applies.
- `.claude/rules/extraction.md` (undated entries, `cancelled`), `calendar.md` (the
  update cue and cancelled bars), `navigation.md` (the counter and the message ↔
  update ↔ booking trail), `frontend.md` (the new files).
- `CHANGELOG.md`; `docs/backlog.md`: move the next step on.
- `docs/decisions.md` has the entry already, "A later email proposes an update".
  Amend it with what the code teaches.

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
  - out of order: §5.7's A and B, applied in both orders, and an old confirmation
    after an applied reroute; a retiming sent before an applied cancellation;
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
- `BookingServiceTest`, `BookingUpdateServiceTest`: one row per booking; retry
  against pending, rejected and applied; undated with no match counts as dropped;
  wrong token; double apply; undo only the latest; refresh closes and reopens;
  purge, wipe; user isolation.
- `tests/integration/Db`: `hasPendingUpdate`, both `updates` filters, the counts,
  with a discarded booking and a second user, on all three databases.
- `BackupServiceTest`: `testAnExportCoversEveryColumn` covers the table; round trip
  with ids remapped; versions 1 and 2; rows for existing bookings skipped.
- Frontend: `updates.spec.ts`, and the filter, notice, bar and `firstUpdate` cases.

There is no real cancellation or change email to test the prompt against yet. The
first one that arrives should be anonymised and added.

## 12. Open

1. **Sales offers.** Suggested in the definition, not accepted yet: a prompt rule
   that an offer to buy something (a seat, a bag) is not part of the booking, so
   "add baggage" never proposes baggage. Recommended: **add it.** Without it such
   emails can produce a wrong proposal, which the user can reject.
2. **Trip dates.** Should the card say when an update moves the booking outside its
   trip's dates? Recommended: **not in this version.** The dates shown for a trip
   are derived from its bookings, so they follow.

Both are to be settled before this spec comes off hold. Neither affects the data
model.

## 13. Order of work

1. `UpdatePlanner`, `FieldAges` and tests. No behaviour changes yet.
2. Migration, entity, mapper; cleanup in purge and wipe; backup format 3.
3. Extraction: undated entries, `cancelled`, prompt.
4. `BookingUpdateService`, creation in `applyExtraction`, `UpdateController`.
5. Read side: filters, flags, summary, detail endpoints, OpenAPI.
6. Booking sidebar: card and History.
7. Lists, calendar, navigation, message sidebar.
8. Docs (§10).

Ship 2 to 6 together: once emails make proposals, the user needs a place to act.
