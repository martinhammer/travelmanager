<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

use Horde_Imap_Client;
use Horde_Imap_Client_Data_Fetch;
use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Fetch_Query;
use Horde_Imap_Client_Ids;
use Horde_Imap_Client_Socket;
use Horde_Mime_Part;
use OCA\TravelManager\Exception\ImapException;
use OCA\TravelManager\Exception\ImapMessageException;
use Psr\Log\LoggerInterface;

/**
 * A mailbox opened read-only (EXAMINE) by {@see HordeImapClient::open()}.
 *
 * **Horde's fetch() never reports a failure.** A refused command or a dropped
 * connection is swallowed (`Horde_Imap_Client_Socket::_fetch`) and comes back as
 * an empty result, exactly like messages that are gone. The cursor moves past
 * gone messages for good, so a message missing from an answer is believed gone
 * only after a second question that cannot be answered with nothing: `UID FETCH *`
 * names the last message of any mailbox that has one ({@see self::newestUid()}).
 *
 * This class is a thin adapter over an untyped third-party library, hence the
 * blanket mixed-type suppressions.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedMethodCall
 * @psalm-suppress MixedArgument
 * @psalm-suppress MixedReturnStatement
 * @psalm-suppress MixedInferredReturnType
 * @psalm-suppress MixedPropertyFetch
 * @psalm-suppress ArgumentTypeCoercion
 * @psalm-suppress PossiblyInvalidCast
 */
class HordeMailboxSession implements IMailboxSession {
	/**
	 * Memory guard on the body text, in bytes (of UTF-8). Not the budget the
	 * model sees: that depends on the attachments too, and is applied by
	 * MessageText::assemble once they are known.
	 */
	private const MAX_BODY_LENGTH = 100000;

	/**
	 * Most bytes downloaded of one text part, before decoding. Far above the
	 * text cap on purpose: that is applied to *text*, and a booking email's
	 * HTML can be ten times the size of what is left once its markup is
	 * stripped, so cutting the download at the text cap would lose the
	 * itinerary of exactly the heaviest emails. This only stops a multi-
	 * megabyte part being held whole in memory. A multiple of 4, so a cut
	 * through base64 still decodes.
	 */
	private const MAX_PART_FETCH = 2 * 1024 * 1024;

	/** What status() reported; every later answer must still be about it. */
	private ?int $uidValidity = null;

	/**
	 * @param \Closure(Horde_Imap_Client_Exception): string $describe
	 */
	public function __construct(
		private Horde_Imap_Client_Socket $client,
		private string $mailbox,
		private LoggerInterface $logger,
		private \Closure $describe,
	) {
	}

	public function status(): MailboxStatus {
		return $this->guarded(function (): MailboxStatus {
			$status = $this->client->status(
				$this->mailbox,
				Horde_Imap_Client::STATUS_UIDVALIDITY | Horde_Imap_Client::STATUS_UIDNEXT,
			);
			$this->uidValidity = (int)($status['uidvalidity'] ?? 0);
			$uidNext = (int)($status['uidnext'] ?? 0);
			return new MailboxStatus($this->uidValidity, $uidNext > 0 ? $uidNext : null);
		});
	}

	public function uidsAbove(int $after): array {
		return $this->guarded(function () use ($after): array {
			$newest = $this->newestUid();
			if ($newest === null || $newest <= $after) {
				return [];
			}
			// Horde cannot write `n:*` (it reads the `*` as 0), so the range ends at
			// the UID just learnt. That also makes the answer checkable.
			return $this->listUids(($after + 1) . ':' . $newest, $newest);
		});
	}

	public function envelopes(array $uids): array {
		if ($uids === []) {
			return [];
		}
		return $this->guarded(function () use ($uids): array {
			$query = new Horde_Imap_Client_Fetch_Query();
			$query->envelope();
			$envelopes = [];
			foreach ($this->fetch($query, $uids) as $uid => $data) {
				if ($data->exists(Horde_Imap_Client::FETCH_ENVELOPE)) {
					$envelopes[$uid] = $this->buildEnvelope($uid, $data);
				}
			}
			$missing = array_values(array_diff($uids, array_keys($envelopes)));
			$present = $this->stillPresent($missing);
			if ($present !== []) {
				throw new ImapException('The mail server did not return the headers of ' . count($present) . ' message(s), the first with UID ' . $present[0]);
			}
			return $envelopes;
		});
	}

	public function message(int $uid): ?ImapMessage {
		return $this->guarded(function () use ($uid): ?ImapMessage {
			$query = new Horde_Imap_Client_Fetch_Query();
			$query->envelope();
			$query->structure();
			$data = $this->fetch($query, [$uid])[$uid] ?? null;
			if ($data === null || !$data->exists(Horde_Imap_Client::FETCH_ENVELOPE) || !$data->exists(Horde_Imap_Client::FETCH_STRUCTURE)) {
				return $this->goneOrUnreadable($uid);
			}

			$structure = $data->getStructure();
			$body = $this->extractText($uid, $structure);
			if ($body === null) {
				return $this->goneOrUnreadable($uid);
			}

			$envelope = $this->buildEnvelope($uid, $data);
			return new ImapMessage(
				$envelope->messageId,
				$uid,
				$this->uidValidity ?? 0,
				$envelope->subject,
				$envelope->date,
				$body,
				$envelope->from,
				// Only worth carrying when there is nothing else to go on.
				$body === '' ? MimeText::describe($structure) : null,
				MimeText::pdfAttachments($structure),
			);
		});
	}

	public function close(): void {
		try {
			$this->client->logout();
		} catch (\Throwable $e) {
			$this->logger->debug('Travel Manager: IMAP logout failed: ' . $e->getMessage());
		}
	}

	/**
	 * @template T
	 * @param \Closure(): T $work
	 * @return T
	 * @throws ImapException
	 */
	private function guarded(\Closure $work): mixed {
		try {
			return $work();
		} catch (Horde_Imap_Client_Exception $e) {
			throw new ImapException('IMAP fetch failed: ' . ($this->describe)($e), 0, $e);
		}
	}

	/**
	 * One FETCH, by UID. A message missing from the result is gone **or** the
	 * command failed; see the class comment.
	 *
	 * @param list<int>|string $uids a list, a range, or Horde_Imap_Client_Ids::LARGEST
	 * @return array<int, Horde_Imap_Client_Data_Fetch>
	 * @throws ImapException when the mailbox was replaced since status()
	 */
	private function fetch(Horde_Imap_Client_Fetch_Query $query, array|string $uids): array {
		$query->uid();
		$rows = [];
		/** @var Horde_Imap_Client_Data_Fetch $data */
		foreach ($this->client->fetch($this->mailbox, $query, ['ids' => new Horde_Imap_Client_Ids($uids)]) as $data) {
			$rows[$data->getUid()] = $data;
		}
		// Afterwards, because the fetch itself may have reconnected. Reopening is a
		// no-op while the mailbox is still selected, and the status is then local.
		$this->client->openMailbox($this->mailbox, Horde_Imap_Client::OPEN_READONLY);
		$status = $this->client->status($this->mailbox, Horde_Imap_Client::STATUS_UIDVALIDITY);
		if ((int)($status['uidvalidity'] ?? 0) !== $this->uidValidity) {
			throw new ImapException('The mailbox changed (UIDVALIDITY) while it was being read');
		}
		return $rows;
	}

	/**
	 * The last message's UID, or null when the mailbox is empty. `*` always names
	 * a message when there is one, so no answer means the request failed.
	 */
	private function newestUid(): ?int {
		$uids = array_keys($this->fetch(new Horde_Imap_Client_Fetch_Query(), Horde_Imap_Client_Ids::LARGEST));
		if ($uids !== []) {
			return max($uids);
		}
		$this->client->noop();
		$status = $this->client->status($this->mailbox, Horde_Imap_Client::STATUS_MESSAGES);
		if ((int)($status['messages'] ?? 0) === 0) {
			return null;
		}
		throw new ImapException('The mail server did not answer a request to list the mailbox');
	}

	/**
	 * The UIDs that exist among those asked for, ascending. $newest must be one of
	 * them: an answer without it is a failed request, not an empty mailbox.
	 *
	 * @param list<int>|string $uids
	 * @return list<int>
	 */
	private function listUids(array|string $uids, int $newest): array {
		$found = array_keys($this->fetch(new Horde_Imap_Client_Fetch_Query(), $uids));
		if (!in_array($newest, $found, true)) {
			throw new ImapException('The mail server did not answer a request to list the mailbox');
		}
		sort($found);
		return $found;
	}

	/**
	 * @param list<int> $uids
	 * @return list<int> those still in the mailbox
	 */
	private function stillPresent(array $uids): array {
		if ($uids === []) {
			return [];
		}
		$newest = $this->newestUid();
		if ($newest === null) {
			return [];
		}
		return array_values(array_intersect($this->listUids(array_values(array_unique([...$uids, $newest])), $newest), $uids));
	}

	/**
	 * @return null when the message is gone
	 * @throws ImapMessageException when it is still there
	 */
	private function goneOrUnreadable(int $uid): null {
		if ($this->stillPresent([$uid]) === []) {
			return null;
		}
		throw new ImapMessageException('The mail server did not return this message (UID ' . $uid . ')');
	}

	private function buildEnvelope(int $uid, Horde_Imap_Client_Data_Fetch $data): ImapEnvelope {
		$envelope = $data->getEnvelope();
		return new ImapEnvelope(
			$uid,
			// Synthetic but stable when the header is missing or cannot be stored.
			MessageId::key($envelope->message_id, $this->uidValidity ?? 0, $uid),
			$envelope->subject,
			$this->firstAddress($envelope->from),
			$this->toDate($envelope->date),
		);
	}

	/**
	 * Format the first From address for display: the personal name when the
	 * sender gave one (that is what a mail client shows and what a human
	 * recognises), otherwise the bare address.
	 *
	 * Horde hands back a Horde_Mail_Rfc822_List, which is untyped and may be
	 * empty; a group address has no `bare_address`, hence the guards.
	 */
	private function firstAddress(mixed $list): ?string {
		if ($list === null) {
			return null;
		}
		foreach ($list as $address) {
			$name = trim((string)($address->personal ?? ''));
			$mail = trim((string)($address->bare_address ?? ''));
			if ($name !== '' && $mail !== '') {
				return $name . ' <' . $mail . '>';
			}
			$single = $name !== '' ? $name : $mail;
			if ($single !== '') {
				return $single;
			}
		}
		return null;
	}

	/**
	 * Fetch and decode the text of every inline text part (see MimeText for
	 * which ones, and why not just the first), normalised to UTF-8 and bounded
	 * by the memory guard. Null when the server did not send them, which is not
	 * the same as an email with no text.
	 */
	private function extractText(int $uid, Horde_Mime_Part $structure): ?string {
		$partIds = MimeText::partIds($structure);
		if ($partIds === []) {
			return '';
		}

		$query = new Horde_Imap_Client_Fetch_Query();
		foreach ($partIds as $partId) {
			// `peek` => do NOT set the \Seen flag (read-only, V6).
			$query->bodyPart($partId, ['peek' => true, 'length' => self::MAX_PART_FETCH]);
		}
		$bodyData = $this->fetch($query, [$uid])[$uid] ?? null;
		if ($bodyData === null || !$bodyData->exists(Horde_Imap_Client::FETCH_BODYPART)) {
			return null;
		}

		$text = MimeText::text($structure, function (Horde_Mime_Part $part) use ($bodyData): string {
			$partId = $part->getMimeId();
			// One part that will not decode costs that part, never the message
			// or the rest of the mailbox read.
			try {
				$part->setContents(
					(string)$bodyData->getBodyPart($partId),
					['encoding' => $bodyData->getBodyPartDecode($partId)],
				);
				return MimeText::toUtf8((string)$part->getContents(), (string)$part->getCharset());
			} catch (\Throwable $e) {
				$this->logger->warning('Travel Manager: could not decode MIME part ' . $partId . ': ' . $e->getMessage());
				return '';
			}
		});
		return $this->normalise($text);
	}

	private function normalise(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
		$text = trim($text);
		if (strlen($text) > self::MAX_BODY_LENGTH) {
			// mb_strcut, not substr: a cut through a multibyte character would
			// leave invalid UTF-8 for the database and the prompt.
			$text = mb_strcut($text, 0, self::MAX_BODY_LENGTH, 'UTF-8');
		}
		return $text;
	}

	private function toDate(mixed $value): ?\DateTimeImmutable {
		if ($value instanceof \DateTimeInterface) {
			return \DateTimeImmutable::createFromInterface($value);
		}
		$string = is_object($value) || is_string($value) ? trim((string)$value) : '';
		if ($string === '') {
			return null;
		}
		try {
			return new \DateTimeImmutable($string);
		} catch (\Throwable) {
			return null;
		}
	}
}
