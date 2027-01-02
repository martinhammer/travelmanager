# Backlog

Open work for this project, including where it deviates from the shared skills
(the `nextcloud` plugin and `~/Code/claude-config/skills`). Not loaded at session
start. One line per item: date, the skill it concerns, what to do.

## Deviations from shared skills
- 2026-11-24 · responsive-layout · List steps are 600/800/1150px of content width instead of Nextcloud's 512/1024; the heading beside the navigation toggle switches at a 620px window width.
- 2026-11-24 · php-backend · `tests/psalm-baseline.xml` exists besides inline suppressions; check it holds only framework false positives.
- 2026-11-24 · eslint-v9-migration · Still on `@nextcloud/eslint-config` 8 with `.eslintrc.cjs` (extends `/vue3`). Migrate to v9 (flat config).

## Next steps

- 2026-11-27 · Manual booking: possibly an "Add booking" for bookings that have
  no confirmation email (accommodation "staying with a friend"). Undecided. If
  built, its button goes in the navigation header beside Refresh, which today
  sits there alone (see "Refresh re-reads, and sits in the navigation" in
  `docs/decisions.md`); on a phone it would need a toolbar home like Refresh's.
- 2026-11-27 · Search: possibly a search across bookings, trips and messages.
  Undecided. If built, use `NcAppNavigationSearch` in the navigation's `#search`
  slot and move Refresh (and any "Add booking") into its `actions` slot, which
  it hides while the field has focus. Settle first what a search does in each
  view (filter the list on screen, or jump to a record) and where it goes on a
  phone, where the navigation is a closed drawer.
- 2026-11-27 · Calendar heading order: the month heading is always
  `${month} ${year}`, which is wrong for locales that put the year first
  (Japanese, Hungarian). Format it with `Intl.DateTimeFormat` (`month: 'long'` /
  `'short'`, `year: 'numeric'`) in the user's locale, ghost copies included.
- 2026-11-27 · Refresh follow-ups, not planned: a "check mailbox now" action in
  the main UI (today only the unpaced `dev/ingest` debugging tool; it would need
  pacing against the background job), refreshing on its
  own when the tab becomes visible again, and an `r` shortcut as in Mail.

- 2027-01-02 · Follow-up emails, left open: there is no real cancellation or
  schedule-change email to test the prompt against (only a rebooking). Anonymise the
  first one that arrives and add it as a fixture. `ForwardedMail` reads English
  headers only; other languages fall back to the date of arrival.
- 2027-01-02 · Train and bus tickets for unnamed passengers keep their entries, but
  the panel shows no count ("2 passengers"). Undecided.

- ⏳ **Next step** (refreshed 2027-01-02): paging (`docs/paging-spec.md`, roadmap
  #17), the mailbox cursor (`docs/mailbox-cursor-spec.md`, roadmap #1) and applying
  follow-up emails (`docs/follow-up-emails-spec.md`, roadmap #2) are in.
  Further prompt work is roadmap #4. The roadmap and its order live in the Travel
  Manager roadmap doc; next come retention and the archive sweep with
  `body_text`/`last_response` GC (#3), and the extraction quality loop (#4).
  Scanned PDF attachments (OCR) and Calendar/Notes projection remain deferred.
