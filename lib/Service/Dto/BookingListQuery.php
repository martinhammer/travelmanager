<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What one request for bookings asks for, validated: see ListQuery, the only
 * thing that should build one from request parameters.
 */
final class BookingListQuery {
	/** Bookings of one trip. */
	public const TRIP_LINKED = 'linked';
	/** Bookings of no trip. */
	public const TRIP_NONE = 'none';
	/** A trip's own bookings plus the confirmed ones that could join it. */
	public const TRIP_LINKABLE = 'linkable';

	/**
	 * @param string $filter a review state, or all / visible / duplicates
	 * @param string|null $type booking type, or null for every type
	 * @param self::TRIP_*|null $tripScope null for no restriction by trip
	 * @param int|null $tripId the trip the scope is about; null for TRIP_NONE
	 * @param string $direction asc, desc or (sort travel only) smart
	 * @param string|null $today the client's local date, set whenever direction is smart
	 * @param string|null $from first day of a range, inclusive; set together with $to
	 * @param bool $details whether rows carry their type-specific details
	 */
	public function __construct(
		public readonly string $filter = 'all',
		public readonly ?string $type = null,
		public readonly ?string $tripScope = null,
		public readonly ?int $tripId = null,
		public readonly string $sort = 'travel',
		public readonly string $direction = 'desc',
		public readonly ?string $today = null,
		public readonly ?string $from = null,
		public readonly ?string $to = null,
		public readonly bool $details = false,
		public readonly int $offset = 0,
		public readonly int $limit = 100,
	) {
	}
}
