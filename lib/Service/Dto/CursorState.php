<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * How far one user's mailbox has been read. See {@see \OCA\TravelManager\Service\MailboxCursor}.
 */
class CursorState {
	public function __construct(
		/** Which mailbox this is about ({@see \OCA\TravelManager\Service\MailboxCursor::fingerprint()}). */
		public readonly string $fingerprint,
		public readonly int $uidValidity,
		/** Every UID at or below this is settled; 0 = none yet. */
		public readonly int $uid,
		/** The UID that keeps failing just above the cursor, 0 when none does. */
		public readonly int $stuckUid = 0,
		/** In how many runs it has failed. */
		public readonly int $stuckRuns = 0,
	) {
	}
}
