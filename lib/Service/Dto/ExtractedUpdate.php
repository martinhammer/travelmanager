<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What a later email said about a booking the user already has. A field that is
 * missing or null means the email did not say, never that it was removed.
 */
final class ExtractedUpdate implements \JsonSerializable {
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

	public static function of(ExtractedBooking $booking): self {
		return new self($booking->status, $booking->provider, $booking->bookingReference, $booking->confirmationNumber, $booking->followUpDetails);
	}

	/**
	 * Read back what jsonSerialize() wrote. Anything unreadable counts as not said.
	 *
	 * @param array<array-key, mixed> $value
	 */
	public static function fromJson(array $value): self {
		$text = static function (string $key) use ($value): ?string {
			/** @var mixed $said */
			$said = $value[$key] ?? null;
			return is_string($said) ? $said : null;
		};
		/** @var mixed $details */
		$details = $value['details'] ?? null;
		return new self(
			$text('status') ?? 'confirmed',
			$text('provider'),
			$text('bookingReference'),
			$text('confirmationNumber'),
			is_array($details) ? $details : [],
		);
	}

	/**
	 * @return array{status: string, provider: ?string, bookingReference: ?string, confirmationNumber: ?string, details: array<array-key, mixed>}
	 */
	public function jsonSerialize(): array {
		return [
			'status' => $this->status,
			'provider' => $this->provider,
			'bookingReference' => $this->bookingReference,
			'confirmationNumber' => $this->confirmationNumber,
			'details' => $this->details,
		];
	}
}
