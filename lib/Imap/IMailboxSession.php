<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

use OCA\TravelManager\Exception\ImapException;
use OCA\TravelManager\Exception\ImapMessageException;

/**
 * One mailbox, open read-only for one read.
 *
 * Every method throws {@see ImapException} when the connection fails or the
 * mailbox's UIDVALIDITY is no longer the one `status()` reported, since the UIDs
 * would then name other messages.
 *
 * **A message left out of an answer is gone from the mailbox**, confirmed with
 * the server. The caller moves its cursor past such a message for good, so an
 * implementation must never leave one out because a request failed.
 */
interface IMailboxSession {
	/** @throws ImapException */
	public function status(): MailboxStatus;

	/**
	 * Every UID above $after, ascending: arrival order, since UIDs increase
	 * strictly within a UIDVALIDITY (RFC 3501).
	 *
	 * @return list<int>
	 * @throws ImapException
	 */
	public function uidsAbove(int $after): array;

	/**
	 * @param list<int> $uids
	 * @return array<int, ImapEnvelope> by UID
	 * @throws ImapException
	 */
	public function envelopes(array $uids): array;

	/**
	 * One whole message, downloaded now; null when it is gone from the mailbox.
	 *
	 * @throws ImapMessageException when only this message cannot be read
	 * @throws ImapException
	 */
	public function message(int $uid): ?ImapMessage;

	public function close(): void;
}
