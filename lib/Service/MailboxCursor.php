<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Imap\MailboxStatus;
use OCA\TravelManager\Service\Dto\CursorAdvance;
use OCA\TravelManager\Service\Dto\CursorState;
use OCA\TravelManager\Service\Dto\ReadPlan;

/**
 * The rules of the mailbox cursor: where a read starts, and how far the cursor
 * moves after it. **Pure and dependency-free**, like QueuePlanner;
 * {@see IngestionService} does the I/O around it.
 *
 * The one promise everything rests on: a UID at or below the cursor is settled,
 * meaning it is in the ledger or gone from the mailbox. Nothing looks at it again.
 */
class MailboxCursor {
	/** Identifies the mailbox a cursor belongs to; UIDs mean nothing in another. */
	public static function fingerprint(string $host, int $port, string $user, string $mailbox): string {
		return sha1(strtolower($host) . '|' . (string)$port . '|' . $user . '|' . $mailbox);
	}

	/**
	 * Starting over reads from UID 0 in every case. That is safe and cheap,
	 * because known mail is recognised by its Message-ID before any body is
	 * downloaded.
	 */
	public function plan(?CursorState $stored, string $fingerprint, MailboxStatus $status): ReadPlan {
		$reason = match (true) {
			$stored === null => ReadPlan::REASON_FIRST_READ,
			$stored->fingerprint !== $fingerprint => ReadPlan::REASON_MAILBOX_CHANGED,
			$stored->uidValidity !== $status->uidValidity => ReadPlan::REASON_UIDVALIDITY_CHANGED,
			default => null,
		};
		if ($stored === null || $reason !== null) {
			return new ReadPlan(ReadPlan::START, new CursorState($fingerprint, $status->uidValidity, 0), $reason);
		}
		if ($status->uidNext !== null && $status->uidNext - 1 <= $stored->uid) {
			return new ReadPlan(ReadPlan::UP_TO_DATE, $stored);
		}
		return new ReadPlan(ReadPlan::READ, $stored);
	}

	/**
	 * Move over the settled UIDs up to the first one that failed.
	 *
	 * A failure holds the cursor, not the run: what was stored above it stays
	 * stored, and is recognised as known next time.
	 *
	 * @param array<int, bool> $outcomes every UID examined, true when settled and
	 *                                   false when it failed. They must be the
	 *                                   lowest ones above the cursor, with none
	 *                                   left out, or the cursor skips mail.
	 * @param int $giveUpAfter runs in which the same UID may fail
	 */
	public function advance(CursorState $state, array $outcomes, int $giveUpAfter): CursorAdvance {
		ksort($outcomes);
		$uid = $state->uid;
		foreach ($outcomes as $examined => $settled) {
			if ($settled) {
				$uid = max($uid, $examined);
				continue;
			}
			$runs = $state->stuckUid === $examined ? $state->stuckRuns + 1 : 1;
			return new CursorAdvance(
				new CursorState($state->fingerprint, $state->uidValidity, $uid, $examined, $runs),
				$runs >= $giveUpAfter ? $examined : null,
			);
		}
		return new CursorAdvance(new CursorState($state->fingerprint, $state->uidValidity, $uid));
	}
}
