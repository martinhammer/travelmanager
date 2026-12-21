---
paths:
  - "lib/Imap/**"
  - "lib/Service/IngestionService.php"
  - "lib/Service/ExtractionQueue.php"
  - "lib/Service/QueuePlanner.php"
  - "tests/unit/Imap/**"
---

# IMAP

- **IMAP / Horde.** `bytestream/horde-imap-client` is a **runtime** dep (in
  `require`, not `require-dev`) so it ships in the `--no-dev` prod build. It is
  **untyped**, so `HordeImapClient` carries blanket `@psalm-suppress Mixed*`
  (adapter-over-untyped-lib) — keep all parsing/decoding logic that *can* be
  typed (e.g. `Imap/Html`) out of that class so it stays analysable and testable.
  Read-only discipline (V6) is enforced two ways: open the mailbox
  `OPEN_READONLY` (EXAMINE) **and** fetch body parts with `['peek' => true]` so
  the `\Seen` flag is never set. Dedup key is the envelope `message_id`
  (`Imap/MessageId::key`: a synthetic `<tm-{uidvalidity}-{uid}@…>` when absent,
  and `<tm-sha1-…@…>` of the whole value when it is longer than its column or
  not valid UTF-8 — **hashed, never cut**, since two ids sharing 255 characters
  would otherwise be one email and the second would never be read). Each text
  part is fetched with a `length` of 2 MiB: far above the text cap, because an
  email's HTML can be ten times its text, so it bounds memory without cutting
  an itinerary.
  **Horde verifies no certificate unless told to** — always pass the `context`
  built by `sslContext`, never construct `Horde_Imap_Client_Socket` without it
  (see the connection decision in `docs/decisions.md`).
- **Read by UID cursor, not by "the last N", and without SEARCH/SORT.** Each run
  takes the UIDs above the user's cursor (`Service/MailboxCursor`, pure) with
  plain `UID FETCH` ranges, envelopes first; a body is downloaded only for a
  Message-ID the ledger does not have. SEARCH/SORT is fragile: some servers (e.g.
  Purelymail) reject a `UID SORT` with no search key as **`UID failed. Illegal
  arguments.`**, and SORT isn't universally supported. Surface real Horde errors
  via the exception's public `$details` (raw server response) — `getMessage()`
  alone is the generic "IMAP error reported by server." (see
  `HordeImapClient::describe()`).
- **The cursor may only pass a settled UID**: in the ledger, or gone from the
  mailbox. Nothing looks below it again, so whatever deletes ledger rows must call
  `ConfigService::resetCursor`, and a run writes its position only if the cursor is
  still where it found it (`moveCursor`), or a wipe during a read would be undone.
- **An empty answer from Horde's `fetch()` proves nothing.** It swallows every
  error, a refused command and a dropped connection alike
  (`Horde_Imap_Client_Socket::_fetch`: "For any other error, ignore the
  Exception"), so failed looks exactly like deleted. `HordeMailboxSession`
  believes a message is gone only after `UID FETCH *` was answered, which names
  the last message of any mailbox that has one, so no answer there is a failure.
- **Horde cannot write `n:*`**: `Horde_Imap_Client_Ids` reads the `*` as 0 and
  sends `0:n`. Ask for `*` alone (`Ids::LARGEST`) and use the UID it returns as the
  end of the range. And in IMAP itself `n:*` always includes the last message,
  even below `n`, so ingestion filters `uid > cursor` whatever the session says.
- **Messages reach the model oldest first, and that is a contract.**
  `IngestionService` stores new mail in ascending **UID** order, run after run, so
  row ids follow arrival and `QueuePlanner` releases them in that order.
  Deduplication treats the first email about a booking as the one that creates it
  and every later one as being *about* that booking, so any other order makes
  "first" arbitrary. UIDs increase strictly with arrival within a UIDVALIDITY
  (RFC 3501), so that is arrival order by definition; never use the order the
  server sent its FETCH responses in. Deliberately **not** the `Date` header
  either — on forwarded mail it is the forwarding time, so it carries no more
  truth than arrival order and is client-controlled besides. One exception, once:
  mail the old "last 20" window missed is read after newer mail already processed,
  on the first run with a cursor. **This orders scheduling only**: extraction is
  asynchronous, so with more than one AI worker the results can still arrive out
  of order. A hard guarantee would mean serialising per user or holding results
  until earlier ones are applied, both of which fight the async design; not done.
- **The body is every inline text part, not Horde's `findBody()`** (2026-10-13).
  `findBody` returns the *first* inline text part, and a real forward
  ("Fwd: Booking Summary and receipt Z6VSLM") reached the model as a bare
  subject line: an empty forward note came first, so the model answered "no
  booking" — correctly, for what it was given — and the row then claimed its text
  was "no longer retained". `MimeText` reads every inline text part in order,
  follows an attached `message/rfc822` (on a forward-as-attachment it *is* the
  content), and within an alternative takes plain only when it is not blank. An
  email that still yields nothing is **never sent**: it lands as
  `failed`/`no_text` with the MIME tree in `error`, because an empty prompt earns
  a confident "no booking" that hides our fault behind the model's verdict.
  Reading more parts surfaced the next trap at once: **`mb_convert_encoding`
  throws `ValueError` on a charset mbstring lacks** (`windows-1256` was the real
  one) — `@` does not stop it, and uncaught it ended the *whole* mailbox read on
  every run. `MimeText::toUtf8` falls back to iconv and always scrubs to valid
  UTF-8, and a part that still fails to decode costs only that part.
