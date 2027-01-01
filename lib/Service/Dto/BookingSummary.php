<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

use OCA\TravelManager\Db\Booking;

/**
 * A booking as a list shows it: without its `details`, and with the facts
 * about it that depend on other rows.
 *
 * @psalm-import-type TravelManagerBookingSummary from \OCA\TravelManager\ResponseDefinitions
 */
final class BookingSummary implements \JsonSerializable {
	/**
	 * @param Booking $booking its `details` are only loaded when $withDetails
	 */
	public function __construct(
		public readonly Booking $booking,
		public readonly bool $hasPossibleDuplicate,
		private readonly bool $hasPendingUpdate = false,
		private readonly bool $withDetails = false,
	) {
	}

	/**
	 * @return TravelManagerBookingSummary
	 */
	public function jsonSerialize(): array {
		$row = $this->booking->jsonSerialize();
		if (!$this->withDetails) {
			unset($row['details']);
		}
		$row['hasPossibleDuplicate'] = $this->hasPossibleDuplicate;
		$row['hasPendingUpdate'] = $this->hasPendingUpdate;
		return $row;
	}
}
