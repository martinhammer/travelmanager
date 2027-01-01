<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What became of one email's news about bookings the user already has.
 */
final class ProposedUpdates {
	/**
	 * @param int $count how many updates were stored
	 * @param list<string> $notes for the message: what the email says and no update can show
	 * @param bool $missedChange whether the email reports a change that was not found in it
	 */
	public function __construct(
		public readonly int $count = 0,
		public readonly array $notes = [],
		public readonly bool $missedChange = false,
	) {
	}
}
