<?php

declare(strict_types=1);

namespace OCA\TravelManager\BackgroundJob;

use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Service\ConfigService;
use OCA\TravelManager\Service\ExtractionQueue;
use OCA\TravelManager\Service\IngestionService;
use OCA\TravelManager\Service\ReadSchedule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Single dispatcher job (decision 4). On each tick it settles extraction tasks
 * that went missing, sends whatever the queue's limits now allow, then enumerates
 * enrolled users and enqueues a {@see UserIngestionJob} for each one whose
 * mailbox is due ({@see ReadSchedule}), isolating per-user failures. Does no IMAP work itself.
 *
 * The tick is the queue's only clock. Task completions keep a backlog moving
 * while work is in flight, but when the hourly budget runs out nothing completes
 * — so this is what resumes sending once the hour rolls on.
 */
class DispatcherJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ConfigService $configService,
		private IJobList $jobList,
		private ExtractionQueue $queue,
		private ProcessedMessageMapper $messageMapper,
		private ReadSchedule $schedule,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		// Nextcloud cron's own cadence. How often a mailbox is read is the user's
		// interval, checked below on every tick.
		$this->setInterval(ConfigService::MIN_INTERVAL_MINUTES * 60);
		$this->setAllowParallelRuns(false);
	}

	protected function run(mixed $argument): void {
		if (!$this->configService->isFeatureEnabled()) {
			return;
		}

		// Reconcile first: a settled lost task frees the slot the pump can then use.
		// Each guarded on its own, so a queue problem never stops mailbox reads.
		try {
			$this->queue->reconcile();
		} catch (\Throwable $e) {
			$this->logger->error('Travel Manager: reconciling extraction tasks failed: ' . $e->getMessage(), ['exception' => $e]);
		}
		try {
			$this->queue->pump();
		} catch (\Throwable $e) {
			$this->logger->error('Travel Manager: sending queued messages failed: ' . $e->getMessage(), ['exception' => $e]);
		}

		$dispatched = 0;
		foreach ($this->configService->getEnabledUserIds() as $userId) {
			try {
				if (!$this->isDue($userId) || $this->jobList->has(UserIngestionJob::class, ['userId' => $userId])) {
					continue;
				}
				$this->jobList->add(UserIngestionJob::class, ['userId' => $userId]);
				$dispatched++;
			} catch (\Throwable $e) {
				$this->logger->error('Travel Manager: could not dispatch ingestion for ' . $userId . ': ' . $e->getMessage(), ['exception' => $e]);
			}
		}

		if ($dispatched > 0) {
			$this->logger->debug('Travel Manager: dispatched ingestion for ' . $dispatched . ' user(s)');
		}
	}

	private function isDue(string $userId): bool {
		$queued = $this->messageMapper->countForUserByStatus($userId, ProcessedMessage::STATUS_QUEUED);
		return $this->schedule->isDue(
			$this->configService->getLastReadAt($userId),
			$this->configService->getIntervalMinutes($userId),
			$this->configService->getCursorBacklog($userId),
			$queued >= IngestionService::QUEUE_AHEAD,
			$this->time->getTime(),
		);
	}
}
