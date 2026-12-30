<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * The parts of a booking an update can change, as plain values for
 * {@see \OCA\TravelManager\Service\UpdatePlanner}.
 */
final class BookingState {
	/**
	 * @param string $status `active`, `cancelled` or `superseded`
	 * @param array<array-key, mixed> $details decoded `bookings.details`
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $status,
		public readonly ?string $provider,
		public readonly ?string $bookingReference,
		public readonly ?string $confirmationNumber,
		public readonly array $details,
	) {
	}
}
