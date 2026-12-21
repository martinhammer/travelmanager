# Complete mailbox coverage (UID cursor) — spec

Status: **implemented** (2026-12-20); where the code differs from the text, an
**Implemented:** note says how and why. Roadmap item **#1**. Lands
**after, or together with,** `docs/paging-spec.md` (#17): this reads the whole
mailbox, and the lists must page before thousands of rows arrive. Also closes
code review item 7 ("Check interval does nothing").

**The first read covers everything in the mailbox** (Martin, 2026-12-20).
§9 keeps a note on what a date cap would change, should one ever be wanted.

## 1. Why

- **`fetchRecent` reads only the newest `rate_limit_per_run` (default 20)
  messages by sequence number** (`HordeImapClient::fetchRecent`). On first
  enrolment everything older is never seen; between two runs, a burst larger
  than 20 loses the overflow. Nothing says so.
- **It downloads the bodies of all 20 on every run**, then throws away the ones
  the ledger already has (`IngestionService::ingestForUser` → `isProcessed`).
  Every 15 minutes, per user, for nothing.
- `messages.imap_uid` and `uid_validity` are stored on every row and read by
  nothing except `fetchParts` (PDF download).
- **The check interval setting is ignored** (code review item 7):
  `DispatcherJob` fans out every enabled user every 15 minutes;
  `interval_minutes` is stored and never read.
- `docs/decisions.md` ("Model load is paced…", "Still open: the read window")
  already names the fix: a UID high-water mark, made safe by the queue.

## 2. Scope

In: a per-user UID cursor; a full first read paced by the existing queue;
moving existing users over with no gaps; UIDVALIDITY resets; a mailbox change;
the check interval; read progress in the settings; resetting the cursor where
the ledger is wiped or replaced.

Out, unchanged: IMAP stays **strictly read-only** (EXAMINE, `BODY.PEEK`, no
flags, no moves, no SEARCH/SORT). Model pacing stays in `QueuePlanner` /
`ExtractionQueue`. Dedup stays by RFC Message-ID. "Check mailbox now" in the
main UI stays roadmap #9.

## 3. The cursor

### 3.1 State

Per user, in `IUserConfig` (app `travelmanager`), written only by ingestion:

| key | value |
|---|---|
| `cursor_mailbox` | fingerprint of the mailbox read: `sha1(lower(host) . '|' . port . '|' . user . '|' . mailbox)` |
| `cursor_uid_validity` | UIDVALIDITY the cursor belongs to |
| `cursor_uid` | highest UID such that **every** UID at or below it is settled (0 = none yet) |
| `cursor_stuck` | `"<uid>:<runs>"` when one UID keeps failing, else empty |
| `cursor_backlog` | UIDs above the cursor at the end of the last read (for progress and catch-up) |
| `last_read_at` | Unix time the last read **started** (success or failure) |

Why user config and not a table: it is one small record per user, it is
server-specific (UIDs mean nothing on another server), and it must **not** go
into a backup. A restored or migrated account simply has no cursor and takes
the "no state" path below, which is safe by construction.

"Settled" means one of: stored as a ledger row (any status), already in the
ledger (same Message-ID), gone from the mailbox between listing and fetching,
or given up on after repeated failures (§3.5).

### 3.2 The pure planner — `Service/MailboxCursor`

**Pure and dependency-free** (guardrail 7), like `QueuePlanner`, with its own
standalone test file. Two functions:

```php
/** What to do this run. */
public function plan(?CursorState $stored, string $fingerprint, MailboxStatus $status): ReadPlan;

/** Where the cursor goes after a run, given each examined UID's outcome. */
public function advance(CursorState $state, array $outcomes /* uid => settled|failed */, int $giveUpAfter): CursorAdvance;
```

`plan` returns one of:
- **START** — no stored state, a different fingerprint, or a different
  UIDVALIDITY. New state `{fingerprint, uidValidity, uid: 0}`; the reason
  (`first_read`, `mailbox_changed`, `uidvalidity_changed`) goes to the activity
  log. Reading from UID 0 is safe for every case because known mail is skipped
  by Message-ID **before** any body is downloaded (§3.3).
- **UP_TO_DATE** — `status.uidNext` is known and `uidNext - 1 <= state.uid`.
  The run ends after `STATUS`: no FETCH at all. This is the common case and
  replaces today's 20 body downloads per run.
- **READ** — read UIDs above `state.uid`.

`advance` moves `uid` to the end of the **contiguous settled prefix** of the
examined UIDs, in ascending order. A failed UID stops the cursor there; UIDs
after it that were stored in the same run stay stored (the ledger is the dedup
record), and are skipped cheaply as known on the next run. See §3.5 for when a
failing UID is given up on.

### 3.3 One run — `IngestionService::ingestForUser`

The IMAP side becomes one session per run instead of a login per call:
`IImapClient::open(ImapConnection): IMailboxSession`, with

```php
interface IMailboxSession {
    public function status(): MailboxStatus;                 // UIDVALIDITY, UIDNEXT, MESSAGES
    /** @return list<int> UIDs > $after, ascending */
    public function uidsAbove(int $after): array;            // UID FETCH <after+1>:* (UID)
    /** @return list<ImapEnvelope> uid, messageId, subject, from, date */
    public function envelopes(array $uids): array;           // UID FETCH … (UID ENVELOPE)
    /** @return list<ImapMessage> as today's buildMessage */
    public function messages(array $uids): array;            // UID FETCH … (BODYSTRUCTURE) + BODY.PEEK parts
    public function close(): void;
}
```

**Implemented:** `messages(array)` became `message(int $uid): ?ImapMessage`, one at
a time, so that a failure belongs to exactly one UID and the store limit is never
overshot; the body was fetched per message anyway. `MailboxStatus` has no
`messages`, which nothing needed.

**Implemented:** two facts about Horde changed the session's inside. Its `fetch()`
swallows every error and returns an empty result, so "missing from the answer" is
not "expunged"; a missing UID is confirmed against `UID FETCH *` first, and a
message that is still there throws `ImapMessageException` (this message) where a
dead connection throws `ImapException` (the run). And it cannot express `n:*`, so
`uidsAbove` asks for `*` and then for `<after+1>:<that UID>`, with or without
UIDNEXT.

Every call checks that UIDVALIDITY has not changed since `status()` and throws
`ImapException` if it has (the run then fails with the cursor untouched, and the
next run takes START). `fetchParts` stays as it is for PDFs.

Steps:

1. Write `last_read_at = now`.
2. `open`, `status`, `plan`. UP_TO_DATE → write `cursor_backlog = 0`, log
   "No new mail", close, release the queue as today, return.
3. **Back-pressure.** If this user already has `QUEUE_AHEAD` (100) or more
   `queued` rows, store nothing new this run: log "N messages are waiting for
   the model; more mail is read as they go", update `cursor_backlog`, return.
   This keeps a big first read from parking thousands of bodies in the table
   long before the model can take them; the queue drains at the admin's pace,
   and reading resumes on the next tick.
4. `uids = uidsAbove(state.uid)`. **Filter `uid > state.uid` in PHP as well**:
   in IMAP, `n:*` always includes the highest UID even when it is below `n`, so
   a mailbox with nothing new answers with its last message. Use
   `<after+1>:<uidNext-1>` when UIDNEXT is known and fall back to `*` only when
   it is not.
5. Walk `uids` ascending in chunks of `ENVELOPE_CHUNK` (200):
   - `envelopes(chunk)`; a UID missing from the answer was expunged → settled.
   - One batch query for which Message-IDs the ledger already has
     (`ProcessedMessageMapper::findKnownMessageIds($uid, list)`, `IN` in slices
     of 500, replacing the per-message `isProcessed`). Known → settled.
   - The unknown ones, in UID order, in groups of 10: `messages(group)` then
     the existing `store()` per message (attachments, `body_text`, `queued` or
     `failed/no_text`). Stored, or a unique-constraint race → settled. Any other
     throwable → failed (logged as today, per message).
   - Stop when the run has stored `rate_limit_per_run` new messages, or has
     examined `EXAMINE_BUDGET` (1000) UIDs. Known mail costs an envelope, not a
     body, so a first pass over a large mailbox of already-processed mail is
     cheap but still bounded per run.
   **Implemented:** the position is written only if the stored cursor is still the
   one this run started from (`ConfigService::moveCursor`), so a wipe or a replace
   import during the read is not undone.
6. `advance`, write the new `cursor_uid` / `cursor_stuck`, and
   `cursor_backlog = count(uids) - examined`.
7. `close`; `release()` the queue as today.

**Order is kept.** New rows are inserted in ascending UID order, run after run,
so row ids follow arrival and `QueuePlanner`'s "oldest first by row id" still
means oldest mail first (`.claude/rules/imap.md`). The one exception is the
move-over in §4, recorded there.

### 3.4 UIDVALIDITY and mailbox changes

- **UIDVALIDITY changed** (server rebuilt the mailbox, folder recreated): START
  from UID 0. Every message is examined again by envelope; everything the
  ledger has is skipped by Message-ID; only genuinely new mail is downloaded.
  Ledger rows keep their old `uid_validity`/`imap_uid`; `fetchParts` already
  refuses a stale UIDVALIDITY, so a retry of such a row uses its retained body,
  as today.
- **Synthetic Message-IDs.** A message with no `Message-ID` header gets
  `<tm-{uidvalidity}-{uid}@…>` (`MessageId::key`), so after a UIDVALIDITY change
  it looks new and is read again. Booking mail virtually always carries the
  header; accepted, recorded in the decision.
- **Mailbox changed** (host, port, user or folder saved differently): the
  fingerprint differs → START. If it is the same mail on a new server, dedup by
  Message-ID makes this a cheap re-scan.

### 3.5 A message that cannot be stored

Code review item 3 is why one bad message must never stop the mailbox. With a
cursor, a failed UID holds the cursor (§3.2) but not the rest of the run. When
the **same** UID is still the first unsettled one after `GIVE_UP_AFTER` (3)
runs, ingestion writes a minimal ledger row for it and moves on:

- `status = failed`, new `failure_kind = read` (constant
  `ProcessedMessage::FAILURE_READ`), subject, sender and `sent_at` from the
  envelope, `error` = the last exception message plus "This email could not be
  read and was skipped.", `body_text = null` (so `canRetry` is false), and the
  Message-ID from the envelope.
- It then counts as **needs attention** and can be discarded, like any failed
  row. The Messages view's notice for `failure_kind = read` says the email was
  skipped and may be read by hand in the mailbox.

If even the envelope cannot be fetched, the run fails as a whole (IMAP error),
the cursor does not move, and the activity log says why, as today.

## 4. Moving existing users over, with no gaps

An existing user has a ledger and **no cursor state**. `plan` returns START
(`first_read`), so the first run after the upgrade reads from UID 0:

- Everything already in the ledger is skipped by Message-ID at envelope cost.
- **Everything the old window missed** (mail older than the first 20 at
  enrolment, and any burst overflow since) is downloaded and queued.

That is "no gaps" by construction: the cursor starts below every message and
only moves over settled UIDs. There is no separate migration code path, no
schema migration, and nothing to backfill in the ledger.

Cost: one `UID FETCH 1:* (UID)` (a few bytes per message) and envelopes for
the whole mailbox, at most 1000 per run; a 5000-message mailbox is walked in
about five runs (five ticks while catching up, §5). Model load: only the mail
that was really missed, paced by the queue.

**Recorded order exception.** Missed older mail reaches the model *after*
newer mail that was already processed. Where an old original confirmation
matches a booking created from a newer email, `BookingMatcher` marks the old one
`related`, which is the correct outcome. This happens once, at the move-over.

## 5. The check interval

- `DispatcherJob` ticks every **5 minutes** (`setInterval(5 * 60)`, Nextcloud
  cron's own cadence), still `setAllowParallelRuns(false)`. Reconcile and pump
  run every tick, which only helps the queue resume sooner.
- A user is dispatched only when due. Pure `Service/ReadSchedule::isDue(?int
  $lastReadAt, int $intervalMinutes, int $backlog, bool $backPressured, int
  $now): bool`:
  - never read → due;
  - **catching up** (`backlog > 0` and not back-pressured) → due every tick: the
    interval is how often to look for *new* mail, not how fast to work through
    a known backlog;
  - otherwise due when `now - lastReadAt >= interval * 60 - 60`. The minute of
    slack stops a 15-minute interval on a 5-minute tick slipping to 20 through
    cron jitter.
- `back-pressured` is read from the same `queued` count as §3.3 step 3, so a
  user waiting on the model is not dialled every 5 minutes for nothing.
- `last_read_at` is written when a read **starts**, so a failing server is
  retried at the user's interval, not every tick. **Implemented:** a failed run also
  sets `cursor_backlog` to 0, since a backlog would make it due every tick after
  all. "Read mailbox now"
  (`POST /api/dev/ingest`) writes it too.
- The interval is clamped to **5–1440** minutes on save (today `max(5, …)`
  only). Default stays 15.
- `UserIngestionJob` keeps re-checking the flags; it does not re-check
  `isDue` (the dispatcher decided, and "has" stops a duplicate job).

## 6. Settings and wording

- **Personal settings**, mailbox section, under the interval field, read-only
  lines from the cursor state (`GET` settings response gains
  `lastReadAt: ?string` (ISO) and `backlog: int`):
  - "Last checked {relative time}" when `last_read_at` is set;
  - "Reading your mailbox: about {n} messages left" while `backlog > 0`;
  - interval helper text: "How often the mailbox is checked for new mail. While
    older mail is still being read, it is read on every background run."
  This moves with the rest of the settings into the app (#18) later.
- **Admin settings**: `rate_limit_per_run` keeps its key and default (20) and
  changes meaning slightly: label "New messages read from each mailbox per
  run"; helper "Already-processed mail is skipped without downloading it.
  Reading only stores messages; the two limits below decide when they reach the
  model."
- **Activity log** (`IngestionLogger`, step `fetch`): the plan and its reason
  ("First read of this mailbox: 1,204 messages to look at", "Mailbox was reset
  by the server (UIDVALIDITY changed): reading it again, known mail is
  skipped", "No new mail"), how many were known / stored / failed, and the
  back-pressure wait.

## 7. Where the ledger is wiped or replaced

The cursor says "everything at or below this UID is in the ledger". Anything
that removes ledger rows must reset it, or that mail is never read again:

- `MaintenanceService::wipeUserData` ("Wipe my data", meant to reprocess the
  same mailbox): delete the `cursor_*` keys after the commit.
- `BackupService::import` with **replace**: delete the `cursor_*` keys after the
  commit. Mail not in the backup is then read again; mail in it is skipped by
  Message-ID. A **merge** import adds rows only and leaves the cursor alone.
- `ConfigService::setUserSettings` does not need to touch the cursor: the
  fingerprint check catches a changed mailbox at read time.

**Implemented:** `BackupFormat` had to learn the failure kind `read`, or a backup
holding such a row would be refused on import. Its version is now 2, as its own rule
asks; version 1 files are still read.

Put the reset in one place (`ConfigService::resetCursor($userId)`), called by
both.

## 8. Code changes

- `Imap/IImapClient`: `fetchRecent` is removed; `open()` and `IMailboxSession`
  added (§3.3); `fetchParts` and `verify` unchanged. `HordeImapClient` keeps the
  socket for the session; `buildMessage`/`extractText` are reused by
  `messages()`. `Imap/ImapEnvelope` and `Imap/MailboxStatus` are new value
  objects.
- `Service/MailboxCursor`, `Service/ReadSchedule` (pure), with
  `Dto/CursorState`, `Dto/ReadPlan`, `Dto/CursorAdvance`.
- `Service/IngestionService::ingestForUser` rewritten per §3.3; `store()`
  unchanged apart from taking an envelope for the give-up row.
- `Db/ProcessedMessageMapper::findKnownMessageIds`; `ProcessedMessage::FAILURE_READ`.
- `Service/ConfigService`: cursor keys, `resetCursor`, interval clamp,
  `lastReadAt`/`backlog` in `getUserSettings`.
- `BackgroundJob/DispatcherJob`: 5-minute tick, `isDue` per user.
- `MaintenanceService`, `BackupService`: `resetCursor`.
- `src/PersonalSettings.vue`, `src/AdminSettings.vue`: wording and the two
  read-only lines; `src/messages.ts` notice for `failure_kind = read`.
- `.claude/rules/imap.md`: replace "Fetch the last N by sequence number" with
  the cursor rule (UID FETCH ranges, the `n:*` filter, envelope-before-body,
  still no SEARCH/SORT), and keep the oldest-first contract.
- `docs/architecture.md`: data-flow box for ingestion.

## 9. Not chosen: a date cap (kept for reference)

Only START changes: instead of UID 0 it starts just below the first message
that arrived on or after the floor date (`today - N months`, computed when the
state is created and stored as `cursor_floor`). Finding it without SEARCH: a
binary search over **sequence numbers** fetching `INTERNALDATE` (about
log2(MESSAGES) tiny fetches), as a pure `FloorSearch::firstAtOrAfter(int
$count, callable $dateAt): ?int` plus one `FETCH <seq> (UID)`. A UIDVALIDITY
reset reuses the stored floor date. Existing users would also only be
gap-filled back to the floor. A user-picked depth adds one setting
(`backfill_months`: 12, 24, or 0 = everything) to the mailbox form.

## 10. Tests

Pure, standalone:
- `MailboxCursorTest`: START for no state / new fingerprint / new UIDVALIDITY;
  UP_TO_DATE when `uidNext - 1 <= uid`; READ otherwise; unknown UIDNEXT reads;
  `advance` over a contiguous prefix, stopping at a failure, passing expunged
  UIDs, and giving up on the same UID after 3 runs (and resetting the count
  when a different UID becomes first).
- `ReadScheduleTest`: never read, interval with the minute of slack, catching
  up every tick, back-pressure overriding catch-up.

`IngestionServiceTest` with a mocked `IMailboxSession`:
- Existing user with ledger rows and no cursor: known mail is never passed to
  `messages()`; missed mail is stored in UID order; the cursor ends at the top.
- `n:*` answering with the last message when nothing is new → nothing stored,
  cursor unchanged.
- Per-run store limit and examine budget; back-pressure stores nothing.
- A failing message in the middle: later ones stored, cursor held; after three
  runs a `failed/read` row and the cursor passes it.
- UIDVALIDITY change mid-run throws and leaves the cursor; next run STARTs.
- No body download for known mail (the main saving).

`DispatcherJob`/`ConfigService`: interval clamp; only due users are queued;
`resetCursor` called by wipe and by replace import (`BackupServiceTest`,
`MaintenanceService`).

## 11. Order of work

1. `MailboxCursor`, `ReadSchedule` and their tests.
2. `IMailboxSession` + `HordeImapClient` session methods; `findKnownMessageIds`.
3. `IngestionService` rewrite + tests; `FAILURE_READ` and its notice.
4. `DispatcherJob` interval; settings fields and wording.
5. `resetCursor` in wipe and replace import.
6. `imap.md` rule, `architecture.md`, CHANGELOG ("Every message in the mailbox
   is now read, including older mail; the check interval setting now works").

Ship with or after the paging spec; on upgrade, every existing user's first run
does the move-over of §4.
