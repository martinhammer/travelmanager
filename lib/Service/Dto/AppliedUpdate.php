<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * An update the user applied, for {@see \OCA\TravelManager\Service\FieldAges}.
 */
final class AppliedUpdate {
	/**
	 * @param string $sentAt when its email was sent, `Y-m-d\TH:i:s`
	 * @param list<UpdateChange> $changes
	 */
	public function __construct(
		public readonly string $sentAt,
		public readonly array $changes,
	) {
	}
}
