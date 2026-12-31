<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * One validated booking from an LLM extraction.
 *
 * The type-specific structure (flight legs + passengers, car supplier/features,
 * hotel stay, …) is carried as a validated associative array in {@see $details}
 * and persisted verbatim as JSON. {@see $startDate}/{@see $endDate} are the
 * derived local wall-clock span (no offset, see V8) used for list ordering.
 */
class ExtractedBooking {
	/**
	 * What the email said, for a booking the user may already have: the details with
	 * the legs kept that have no date. Never stored as a booking.
	 *
	 * @var array<array-key, mixed>
	 */
	public readonly array $followUpDetails;

	/**
	 * @param array<array-key, mixed> $details
	 * @param array<array-key, mixed>|null $followUpDetails null when they are the same
	 */
	public function __construct(
		public readonly string $type,
		public readonly ?string $provider,
		public readonly ?string $bookingReference,
		public readonly ?string $confirmationNumber,
		public readonly string $status,
		public readonly ?string $title,
		public readonly array $details,
		public readonly ?string $startDate = null,
		public readonly ?string $endDate = null,
		public readonly ?float $confidence = null,
		?array $followUpDetails = null,
	) {
		$this->followUpDetails = $followUpDetails ?? $details;
	}
}
