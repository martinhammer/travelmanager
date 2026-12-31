<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * One validated update of a booking from a backup file. Dates are local wall-clock
 * `Y-m-d\TH:i:s` strings (no offset, V8).
 */
class BackupUpdate {
	/**
	 * @param list<array<array-key, mixed>> $extracted what the email said
	 * @param list<array<array-key, mixed>>|null $changes what applying it changed
	 */
	public function __construct(
		/** Both ids are the exporting server's: only meaningful inside the file. */
		public readonly int $id,
		public readonly int $bookingId,
		public readonly string $sourceMessageId,
		public readonly string $sentAt,
		public readonly array $extracted,
		public readonly string $state,
		public readonly ?string $reason,
		public readonly ?array $changes,
		public readonly ?string $createdAt,
		public readonly ?string $decidedAt,
	) {
	}
}
