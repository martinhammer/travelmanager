<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * The outcome of persisting one message's extracted bookings.
 *
 * The first email about a booking creates it. What a later one says about it is
 * proposed as an update and never written by itself: an extraction is a full
 * replacement, not a patch, so writing it would erase what the email left out.
 */
class AppliedExtraction {
	/**
	 * @param int $created bookings newly stored from this message
	 * @param list<RelatedBooking> $related one entry per booking this message
	 *                                      relates to — whether it was suppressed
	 *                                      as a duplicate or stored and flagged as
	 *                                      a possible one
	 * @param list<ExtractionIssue> $issues undated bookings that matched nothing and were
	 *                                      no follow-up: the app could not read them
	 * @param list<string> $unmatched one line per follow-up whose booking was not found.
	 *                                Not an issue: the email was read, and a retry
	 *                                helps once the original has been
	 * @param ProposedUpdates $proposed what the email says about the bookings it is about
	 */
	public function __construct(
		public readonly int $created,
		public readonly array $related = [],
		public readonly array $issues = [],
		public readonly array $unmatched = [],
		public readonly ProposedUpdates $proposed = new ProposedUpdates(),
	) {
	}

	/**
	 * One line per related booking, for the activity log and the message row.
	 *
	 * Slug-prefixed like ExtractionResult::describeIssues(), for the same
	 * reason: the prose explains, but the slug is what you grep the ledger for
	 * when a suppression turns out to have been wrong.
	 */
	public function describeRelated(): string {
		return implode("\n", array_map(
			static fn (RelatedBooking $entry): string => '- [' . $entry->reason . '] ' . $entry->description,
			$this->related,
		));
	}

	/**
	 * Whether the bookings this message relates to leave the user something to look
	 * into: a possible duplicate, or a change the app missed. An update to decide on
	 * is not that; it waits on its booking.
	 */
	public function needsALook(): bool {
		return $this->proposed->missedChange
			|| array_filter($this->related, static fn (RelatedBooking $entry): bool => !$entry->suppressed) !== [];
	}

	/**
	 * The ids of the bookings this message is *about* without having created
	 * them, for storing on the message so the UI can offer to open them.
	 *
	 * **Suppressed matches only.** A possible duplicate is a relation between two
	 * bookings, not between an email and a booking, and it lives on
	 * `bookings.possible_duplicate_of` instead — otherwise this column would mean
	 * two different things at once and no label could be right for both.
	 *
	 * @return list<int>
	 */
	public function relatedBookingIds(): array {
		return array_values(array_unique(array_map(
			static fn (RelatedBooking $entry): int => $entry->bookingId,
			array_filter($this->related, static fn (RelatedBooking $entry): bool => $entry->suppressed),
		)));
	}
}
