<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/** Where the cursor goes after a run. */
class CursorAdvance {
	public function __construct(
		public readonly CursorState $state,
		/**
		 * The UID that has now failed often enough to be given up on, or null.
		 * `state` still stops below it: only once it is recorded in the ledger
		 * does it count as settled.
		 */
		public readonly ?int $giveUp = null,
	) {
	}
}
