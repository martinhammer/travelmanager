# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- First release
- The Messages and Bookings lists show everything, loading more rows as you
  scroll. Messages used to stop at the newest 200.
- Every message in the mailbox is now read, including older mail. Until now each
  read looked only at the newest 20, so older mail, and any larger burst, was
  missed. The first run after the update goes through the whole mailbox and picks up
  what was missed; mail already processed is skipped.
- The settings show when the mailbox was last checked and how much is left to read.
- An email that cannot be read after three tries is listed in Messages as failed and
  skipped, instead of being tried for ever.
- API: `GET /api/summary`, `GET /api/bookings/{id}`, `GET /api/messages/{id}` and
  `GET /api/trips/{id}`.

### Changed

- Bookings has four filters: All, To review, Confirmed, Archived & discarded. To
  review holds the drafts, the possible duplicates and the bookings with an update
  to decide on, and the number beside Bookings in the navigation now counts them all.
- Messages has six: All, Waiting, Problems, Bookings, No booking, Discarded. A
  discarded message is listed under All and Discarded only.
- An email with no booking in it can be discarded.
- A later email about a booking you have now proposes an update to it: new times, a
  rebooking, seats, another passenger, a cancellation. The booking changes only when
  you apply the update, and that can be undone.
- A booking's panel shows a proposed update as a table of what is there now and what
  the email says, with Apply update and Reject. Every update is listed under Related,
  with Undo beside the latest one applied.
- An icon in the Bookings list, a tooltip and a button in the calendar, and "Update
  pending" in Messages show where an update waits. Restoring an email takes back the
  rejection of its update.
- A cancelled leg is struck through, and a flight with seats for several passengers
  lists them by name.
- An email whose every proposed update was rejected is listed under Discarded.
- API: `POST /api/updates/{id}/apply`, `/reject`, `/reopen` and `/undo`. Booking rows
  have `hasPendingUpdate`, message rows `updateState` and `canRestore`, and a booking
  or message on its own has its `updates`.
- Which of two emails is the newer goes by the date of the original when they were
  forwarded, so the order in which you forward them does not matter.
- Emails are ordered by the moment they were sent, whatever time zone the sender
  writes it in. Emails already read keep the time they were stored with.
- An email that changes or cancels a booking without giving its dates is now
  recognised by its reference. If you do not have that booking, the email is listed
  under Discarded as "Update rejected"; retry it once the original has been read.
- A date without a year is now read by the day the email was sent, also for a
  forwarded email. When the model makes up a year that cannot be right, the app
  corrects it and says so on the message.
- A form of address such as "Dear Traveler" no longer becomes a passenger.
- The model is asked to mark cancelled legs, to leave out what a follow-up email does
  not say, and to ignore offers to buy something.
- Message statuses are reworded: "Bookings extracted" is now "New booking", and
  "Rejected" is "Invalid". A booking's "Source email" is now "Message".
- API: the `filter` values of `GET /api/bookings` are now `all`, `review`, `settled`,
  `put_away` and `visible`, and those of `GET /api/messages` `all`, `waiting`,
  `attention`, `bookings`, `no_booking` and `discarded`. In `GET /api/summary`,
  `bookingsToReview` replaces `draftBookings` and `possibleDuplicates`.
- The check interval setting now works (5 minutes to one day). Before, every mailbox
  was read every 15 minutes whatever it said.
- Mail already processed is no longer downloaded again on every read.
- The admin setting for messages read per run now counts new messages only.
- Backup files are now format version 3. Older backups can still be imported; an
  older version of the app refuses the new ones.
- **Breaking for API users:** `GET /api/bookings` and `GET /api/messages` return a
  page, `{items, total, offset, limit}`, instead of a bare array: 100 rows unless
  `limit` (at most 500) says otherwise. Rows no longer carry `details` and
  `lastResponse`; read those from the single record. An unknown filter or sort
  is now a 400.
- `GET /api/trips` rows carry the trip's derived dates, booking types and count.
