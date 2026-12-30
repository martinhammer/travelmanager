<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * One change an update makes to a booking.
 *
 * `path` is a header field (`status`, `provider`, `bookingReference`,
 * `confirmationNumber`) or a place in `details`, dot-separated and **as `details`
 * is before the whole change set**: `segments.1.departureLocal`, `segments.0-1`
 * for a block, the next free index for something added. A null `before` means
 * there was nothing.
 */
final class UpdateChange implements \JsonSerializable {
	public const FIELD = 'field';
	public const CANCEL_BOOKING = 'cancel_booking';
	public const CANCEL_LEG = 'cancel_leg';
	public const ADD_PASSENGER = 'add_passenger';
	public const REPLACE_LEGS = 'replace_legs';
	public const ADD_LEG = 'add_leg';
	/**
	 * The legs had to be put back in departure order. Bookkeeping that lets undo
	 * find them again, not something to show: it only ever comes with a change
	 * that caused it. See {@see \OCA\TravelManager\Service\LegLayout}.
	 */
	public const ORDER_LEGS = 'order_legs';

	private const KINDS = [
		self::FIELD, self::CANCEL_BOOKING, self::CANCEL_LEG, self::ADD_PASSENGER,
		self::REPLACE_LEGS, self::ADD_LEG, self::ORDER_LEGS,
	];

	/**
	 * @param string|null $replacedAt set only on a change that is shown but not
	 *                                made: when the newer email that decided it was sent
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $path,
		public readonly mixed $before,
		public readonly mixed $after,
		public readonly ?string $replacedAt = null,
	) {
	}

	/**
	 * Read back what jsonSerialize() wrote, or null when it is not a change.
	 */
	public static function fromJson(mixed $value): ?self {
		if (!is_array($value)) {
			return null;
		}
		$kind = $value['kind'] ?? null;
		$path = $value['path'] ?? null;
		if (!is_string($path) || $path === '' || !is_string($kind) || !in_array($kind, self::KINDS, true)) {
			return null;
		}
		return new self($kind, $path, $value['before'] ?? null, $value['after'] ?? null);
	}

	/**
	 * @return array{kind: string, path: string, before: mixed, after: mixed, replacedAt?: string}
	 */
	public function jsonSerialize(): array {
		$json = ['kind' => $this->kind, 'path' => $this->path, 'before' => $this->before, 'after' => $this->after];
		if ($this->replacedAt !== null) {
			$json['replacedAt'] = $this->replacedAt;
		}
		return $json;
	}
}
