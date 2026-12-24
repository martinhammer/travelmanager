<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

/**
 * The headers of one message: enough to recognise mail the ledger already has,
 * and to name a message that could not be read. No body is downloaded for it.
 */
class ImapEnvelope {
	public function __construct(
		public readonly int $uid,
		/** The dedup key, as {@see MessageId::key()} makes it. */
		public readonly string $messageId,
		public readonly string $subject,
		/** The From address as displayed, or null when the envelope carried none. */
		public readonly ?string $from,
		public readonly ?\DateTimeImmutable $date,
	) {
	}
}
