<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What the bookings linked to a trip add up to. Derived every time: the trip's
 * own stored dates go stale the moment a booking is linked or unlinked.
 */
final class TripFacts {
	/**
	 * @param string|null $spanStart earliest start as Y-m-d, null when no booking is dated
	 * @param string|null $spanEnd latest end as Y-m-d
	 * @param list<string> $bookingTypes distinct types, sorted
	 */
	public function __construct(
		public readonly ?string $spanStart = null,
		public readonly ?string $spanEnd = null,
		public readonly array $bookingTypes = [],
		public readonly int $bookingCount = 0,
	) {
	}

	/** These facts with the bookings of one more type folded in. */
	public function with(string $type, ?string $start, ?string $end, int $count): self {
		$types = [...$this->bookingTypes, $type];
		sort($types);
		return new self(
			$this->spanStart === null || ($start !== null && $start < $this->spanStart) ? $start : $this->spanStart,
			$this->spanEnd === null || ($end !== null && $end > $this->spanEnd) ? $end : $this->spanEnd,
			$types,
			$this->bookingCount + $count,
		);
	}
}
