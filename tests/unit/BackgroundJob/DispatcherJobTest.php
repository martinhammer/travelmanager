<?php

declare(strict_types=1);

namespace BackgroundJob;

use OCA\TravelManager\BackgroundJob\DispatcherJob;
use OCA\TravelManager\BackgroundJob\UserIngestionJob;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Service\ConfigService;
use OCA\TravelManager\Service\ExtractionQueue;
use OCA\TravelManager\Service\IngestionService;
use OCA\TravelManager\Service\ReadSchedule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class DispatcherJobTest extends TestCase {
	private const NOW = 1_800_000_000;

	/**
	 * @param array<string, array{last: ?int, backlog?: int, queued?: int}> $users
	 * @param list<string> $broken users whose state cannot be read
	 * @return list<string> the users a job was queued for
	 */
	private function dispatch(array $users, array $broken = []): array {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$config = $this->createMock(ConfigService::class);
		$config->method('isFeatureEnabled')->willReturn(true);
		$config->method('getEnabledUserIds')->willReturn(array_keys($users));
		$config->method('getIntervalMinutes')->willReturn(15);
		$config->method('getLastReadAt')->willReturnCallback(static fn (string $u): ?int => $users[$u]['last']);
		$config->method('getCursorBacklog')->willReturnCallback(static fn (string $u): int => $users[$u]['backlog'] ?? 0);
		$mapper = $this->createMock(ProcessedMessageMapper::class);
		$mapper->method('countForUserByStatus')->willReturnCallback(static function (string $u) use ($users, $broken): int {
			if (in_array($u, $broken, true)) {
				throw new \RuntimeException('no');
			}
			return $users[$u]['queued'] ?? 0;
		});
		$dispatched = [];
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(static function (string $job, array $argument) use (&$dispatched): void {
			self::assertSame(UserIngestionJob::class, $job);
			$dispatched[] = $argument['userId'];
		});

		$job = new DispatcherJob(
			$time, $config, $jobs, $this->createMock(ExtractionQueue::class), $mapper, new ReadSchedule(), $this->createMock(LoggerInterface::class),
		);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		return $dispatched;
	}

	public function testOnlyUsersWhoseMailboxIsDueAreQueued(): void {
		$this->assertSame(['never', 'due', 'catching-up'], $this->dispatch([
			'never' => ['last' => null],
			'recent' => ['last' => self::NOW - 300],
			'due' => ['last' => self::NOW - 900],
			'catching-up' => ['last' => self::NOW - 300, 'backlog' => 40],
			'model-busy' => ['last' => self::NOW - 300, 'backlog' => 40, 'queued' => IngestionService::QUEUE_AHEAD],
		]));
	}

	public function testOneUsersFailureDoesNotStopTheOthers(): void {
		$this->assertSame(['fine'], $this->dispatch(['broken' => ['last' => null], 'fine' => ['last' => null]], ['broken']));
	}
}
