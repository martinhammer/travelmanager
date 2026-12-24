<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

use OCA\TravelManager\Exception\ImapException;

/**
 * Read-only IMAP consumer for a user's dedicated travel mailbox.
 *
 * The app never modifies the mailbox (no flags, no moves — see V6); dedup is
 * tracked entirely in the app database. Implementations are independent of the
 * Mail app and bundle their own (back-end only) IMAP protocol library (V3).
 */
interface IImapClient {
	/**
	 * Open the mailbox read-only, for one read. The caller closes the session.
	 *
	 * @throws ImapException on connection/auth/protocol failure
	 */
	public function open(ImapConnection $connection): IMailboxSession;

	/**
	 * Download parts of one message, decoded (base64 and quoted-printable
	 * undone), keyed by MIME id. Read-only like everything here (V6).
	 *
	 * @param list<string> $mimeIds
	 * @return array<string, string> a part missing from the result could not be fetched
	 * @throws ImapException on connection/auth/protocol failure, or when the
	 *                       mailbox's UIDVALIDITY no longer matches — the UID then
	 *                       names a different message, if any
	 */
	public function fetchParts(ImapConnection $connection, int $uidValidity, int $uid, array $mimeIds): array;

	/**
	 * Verify that the given connection can authenticate and open the mailbox.
	 *
	 * @throws ImapException when the mailbox cannot be opened
	 */
	public function verify(ImapConnection $connection): void;
}
