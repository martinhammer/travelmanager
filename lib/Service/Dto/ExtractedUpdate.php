<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What a later email said about a booking the user already has. A field that is
 * missing or null means the email did not say, never that it was removed.
 */
final class ExtractedUpdate {
	/**
	 * @param string $status `confirmed`, `cancelled` or `changed`, as the model gave it
	 * @param array<array-key, mixed> $details
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?string $provider,
		public readonly ?string $bookingReference,
		public readonly ?string $confirmationNumber,
		public readonly array $details,
	) {
	}
}
