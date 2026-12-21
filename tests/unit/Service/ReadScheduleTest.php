<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\ReadSchedule;
use PHPUnit\Framework\TestCase;

/** When a mailbox is due. Pure — runs under the standalone bootstrap. */
final class ReadScheduleTest extends TestCase {
	private const NOW = 1_800_000_000;

	private function isDue(?int $minutesAgo, int $interval = 15, int $backlog = 0, bool $backPressured = false, int $extraSeconds = 0): bool {
		$last = $minutesAgo === null ? null : self::NOW - $minutesAgo * 60 - $extraSeconds;
		return (new ReadSchedule())->isDue($last, $interval, $backlog, $backPressured, self::NOW);
	}

	public function testAMailboxNeverReadIsDue(): void {
		$this->assertTrue($this->isDue(null));
		$this->assertTrue($this->isDue(null, backPressured: true));
	}

	public function testDueAtTheIntervalWithAMinuteOfSlack(): void {
		$this->assertFalse($this->isDue(10));
		$this->assertFalse($this->isDue(13, extraSeconds: 59));
		$this->assertTrue($this->isDue(14));
		$this->assertTrue($this->isDue(15));
		$this->assertFalse($this->isDue(15, interval: 60));
	}

	public function testCatchingUpIsDueOnEveryTick(): void {
		$this->assertTrue($this->isDue(1, interval: 1440, backlog: 1));
	}

	public function testWaitingForTheModelFallsBackToTheInterval(): void {
		$this->assertFalse($this->isDue(5, backlog: 500, backPressured: true));
		$this->assertTrue($this->isDue(15, backlog: 500, backPressured: true));
	}
}
