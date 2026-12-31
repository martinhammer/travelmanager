<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * A booking the model reported without the dates it takes to store one, but with a
 * reference: "Your booking K7QX2M is cancelled". It can only be about a booking the
 * user already has, so whether it is a loss is known only after looking for that one.
 */
final class UndatedBooking {
	public function __construct(
		/** For the matcher only, never stored: its details are what the email said. */
		public readonly ExtractedBooking $booking,
		/** What to report when it turns out to be a booking we could not read. */
		public readonly ExtractionIssue $issue,
	) {
	}
}
