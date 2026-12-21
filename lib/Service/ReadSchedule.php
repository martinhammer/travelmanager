<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * Whether a user's mailbox is due for a read. **Pure and dependency-free.**
 */
class ReadSchedule {
	/**
	 * Cron never ticks exactly on time. Without this, a 15-minute interval on a
	 * 5-minute tick slips to 20 whenever a tick comes a second early.
	 */
	private const SLACK_SECONDS = 60;

	/**
	 * @param int|null $lastReadAt when the last read started, null when never
	 * @param int $backlog messages known to be waiting in the mailbox
	 * @param bool $backPressured whether reading is on hold until the model catches up
	 */
	public function isDue(?int $lastReadAt, int $intervalMinutes, int $backlog, bool $backPressured, int $now): bool {
		if ($lastReadAt === null) {
			return true;
		}
		// The interval says how often to look for *new* mail, not how fast to
		// work through mail already known to be there.
		if ($backlog > 0 && !$backPressured) {
			return true;
		}
		return $now - $lastReadAt >= $intervalMinutes * 60 - self::SLACK_SECONDS;
	}
}
