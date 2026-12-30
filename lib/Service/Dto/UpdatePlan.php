<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What an email would change on a booking as the booking stands now.
 */
final class UpdatePlan {
	/** A newer email decided everything this one says. */
	public const REASON_REPLACED = 'replaced';
	/** The booking already says everything this email does. */
	public const REASON_NOTHING_NEW = 'nothing_new';

	/** Why there is nothing to change, or null while there is something. */
	public readonly ?string $reason;
	/** Identifies the changes, so that what is applied is what was shown. */
	public readonly string $token;

	/**
	 * @param list<UpdateChange> $changes
	 * @param list<UpdateChange> $replaced shown struck through, never written
	 * @param list<string> $notes for the message's notes, not for the card
	 * @param bool $legsNotPlaced whether the email gave a leg that is on the booking
	 *                            under no reading and says too little to add
	 */
	public function __construct(
		public readonly array $changes,
		public readonly array $replaced,
		public readonly array $notes,
		public readonly bool $legsNotPlaced,
	) {
		$this->reason = match (true) {
			$changes !== [] => null,
			$replaced !== [] => self::REASON_REPLACED,
			default => self::REASON_NOTHING_NEW,
		};
		$this->token = hash('sha256', (string)json_encode($changes, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
	}
}
