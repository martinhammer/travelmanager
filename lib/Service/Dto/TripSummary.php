<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

use OCA\TravelManager\Db\Trip;

/**
 * A trip with what its linked bookings say about it.
 *
 * @psalm-import-type TravelManagerTripSummary from \OCA\TravelManager\ResponseDefinitions
 */
final class TripSummary implements \JsonSerializable {
	public function __construct(
		private readonly Trip $trip,
		private readonly TripFacts $facts,
	) {
	}

	/**
	 * @return TravelManagerTripSummary
	 */
	public function jsonSerialize(): array {
		$row = $this->trip->jsonSerialize();
		$row['spanStart'] = $this->facts->spanStart;
		$row['spanEnd'] = $this->facts->spanEnd;
		$row['bookingTypes'] = $this->facts->bookingTypes;
		$row['bookingCount'] = $this->facts->bookingCount;
		return $row;
	}
}
