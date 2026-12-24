<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

/**
 * What the server says about a mailbox when it is opened. Pure, so the cursor
 * rules that read it can be too.
 */
class MailboxStatus {
	public function __construct(
		public readonly int $uidValidity,
		/** The UID the next message will get; null when the server does not say. */
		public readonly ?int $uidNext,
	) {
	}
}
