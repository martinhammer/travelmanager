<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Db\IngestionLog;
use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Db\TaskMap;
use OCA\TravelManager\Db\TaskMapMapper;
use OCA\TravelManager\Exception\ExtractionException;
use OCA\TravelManager\Llm\ILlmService;
use OCA\TravelManager\Service\Dto\AppliedExtraction;
use OCA\TravelManager\Service\Dto\ExtractionResult;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * Maps a completed Task Processing task back to its source message/user (V5),
 * validates the LLM output and persists the resulting draft bookings.
 *
 * Runs in the cron / AI-worker process with no request context, so all
 * correlation comes from the persisted TaskMap.
 */
class ExtractionResultHandler {
	/** Matches the activity log's context cap; a diagnostic, not an archive. */
	private const MAX_RESPONSE_CHARS = 20000;

	public function __construct(
		private TaskMapMapper $taskMapMapper,
		private ProcessedMessageMapper $processedMessageMapper,
		private ExtractionService $extractionService,
		private BookingService $bookingService,
		private ILlmService $llmService,
		private LoggerInterface $logger,
		private IngestionLogger $activityLog,
	) {
	}

	/**
	 * @param array<array-key, mixed> $output
	 */
	public function handleSuccess(int $taskId, array $output): void {
		$map = $this->taskMapMapper->findByTaskId($taskId);
		if ($map === null) {
			return; // Not one of our tasks.
		}
		// Claimed before anything is written. The listener and
		// ExtractionQueue::reconcile() can both arrive at one task — the
		// reconciler exists for events that went missing — and applying an
		// extraction twice would match its own bookings and rewrite the row from
		// "created" to "related". Settled first, a crash below leaves the message
		// `processing` with no pending task, which the reconciler fails as
		// retryable; settled last, it left the task pending to be applied again.
		if ($map->getStatus() !== TaskMap::STATUS_PENDING || !$this->taskMapMapper->settle($map->getId(), TaskMap::STATUS_COMPLETED)) {
			return;
		}

		$userId = $map->getUserId();
		$text = $this->llmService->readOutputText($output);
		$message = $this->processedMessageMapper->findByMessageId($userId, $map->getMessageId());

		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_LLM_RESPONSE,
			'Model response received for task #' . $taskId . ' (' . ($text === null ? 'empty' : mb_strlen($text) . ' chars') . ')',
			$text,
		);

		// Set before any branch below: setMessageStatus() is what persists the
		// row, so every outcome carries the response that produced it.
		$this->setLastResponse($message, $text);

		try {
			if ($text === null) {
				throw new ExtractionException('Task output contained no text');
			}
			$result = $this->extractionService->parseAndValidate(
				$text,
				$message?->getBodyText(),
				ForwardedMail::sentAt($message?->getSentAt(), $message?->getSubject(), $message?->getBodyText() ?? '')?->format('Y-m-d'),
			);
			// Set before any branch, like the response above: every outcome carries
			// the issues that produced it, and the UI branches on these slugs.
			$this->setIssueReasons($message, $result->reasonSlugs());
			$applied = $this->bookingService->applyExtraction($userId, $map->getMessageId(), $result->bookings, $result->undated);
			// Whether an undated booking is a loss was only known once it was looked for.
			$result = $result->withIssues($applied->issues);
			$this->setIssueReasons($message, $result->reasonSlugs());
			// Kept as ids, not only as prose in the notes: this is the link the
			// Messages view offers to open.
			$this->setRelatedBookingIds($message, $applied->relatedBookingIds());
			$count = $applied->created;
			$dropped = $result->droppedCount();

			// Bookings this email matched are always reported, whatever else
			// happened: what the email is about is not to be found out from its
			// new bookings alone.
			if ($applied->related !== []) {
				$summary = 'Task #' . $taskId . ' relates to ' . count($applied->related) . ' booking(s) you already have'
					. ' — ' . $applied->proposed->count . ' update(s) proposed';
				$details = implode("\n", [$applied->describeRelated(), ...$applied->proposed->notes]);
				if ($applied->needsALook()) {
					$this->activityLog->warning($userId, IngestionLog::STEP_PERSIST, $summary, $details);
				} else {
					$this->activityLog->info($userId, IngestionLog::STEP_PERSIST, $summary, $details);
				}
			}

			if ($applied->unmatched !== []) {
				$this->activityLog->warning(
					$userId,
					IngestionLog::STEP_PERSIST,
					'Task #' . $taskId . ' changes ' . count($applied->unmatched) . ' booking(s) you do not have',
					implode("\n", $applied->unmatched),
				);
			}

			if ($count > 0) {
				// Issues on an otherwise successful run (a repaired response, a
				// dropped leg) are still recorded on the row — they are how a
				// degrading model shows up before it starts failing outright.
				$this->setMessageStatus(
					$message,
					ProcessedMessage::STATUS_PROCESSED,
					$this->combineNotes($result->issues === [] ? null : $result->describeIssues(), $applied),
				);
				$this->activityLog->info($userId, IngestionLog::STEP_PERSIST, 'Saved ' . $count . ' draft booking(s) from task #' . $taskId);
			} elseif ($dropped > 0) {
				// The model found bookings we then refused: retry-worthy, and the
				// opposite of "this email had nothing in it".
				$this->setMessageStatus($message, ProcessedMessage::STATUS_DROPPED, $this->combineNotes($result->describeIssues(), $applied));
				$this->activityLog->warning(
					$userId,
					IngestionLog::STEP_PERSIST,
					'Rejected all ' . $dropped . ' booking(s) the model returned for task #' . $taskId . ' — nothing saved',
					$this->describeIssues($map->getMessageId(), $result, $text),
				);
			} elseif ($applied->related !== []) {
				// Nothing new, but not an empty email either: everything in it
				// belongs to a booking the user already has.
				$this->setMessageStatus(
					$message,
					ProcessedMessage::STATUS_RELATED,
					$this->combineNotes($result->issues === [] ? null : $result->describeIssues(), $applied),
				);
			} elseif ($applied->unmatched !== []) {
				$this->setMessageStatus(
					$message,
					ProcessedMessage::STATUS_UNMATCHED,
					$this->combineNotes($result->issues === [] ? null : $result->describeIssues(), $applied),
				);
			} else {
				$this->setMessageStatus(
					$message,
					ProcessedMessage::STATUS_NO_BOOKING,
					$result->issues === [] ? null : $result->describeIssues(),
				);
				$this->activityLog->info($userId, IngestionLog::STEP_PERSIST, 'No travel booking found in task #' . $taskId . ' — nothing saved');
			}

			// Repairs and partial losses (e.g. a flight that kept 2 of 3 legs) do
			// not change the message status, but must not pass unnoticed either.
			// The dropped branch above already logged its own issues.
			if ($result->issues !== [] && ($count > 0 || $dropped === 0)) {
				$this->activityLog->warning(
					$userId,
					IngestionLog::STEP_PERSIST,
					'Saved task #' . $taskId . ' with ' . count($result->issues) . ' extraction issue(s)',
					$this->describeIssues($map->getMessageId(), $result, $text),
				);
			}
		} catch (ExtractionException $e) {
			$this->logger->info('Travel Manager: extraction validation failed for task ' . $taskId . ': ' . $e->getMessage());
			$this->activityLog->warning(
				$userId,
				IngestionLog::STEP_PERSIST,
				'Could not parse model output for task #' . $taskId . ': ' . $e->getMessage(),
				$this->describeParseFailure($map->getMessageId(), $e->getMessage(), $text),
			);
			$this->setMessageStatus($message, ProcessedMessage::STATUS_FAILED, $e->getMessage(), ProcessedMessage::FAILURE_VALIDATION);
		} catch (\Throwable $e) {
			$this->logger->error('Travel Manager: failed to persist extraction for task ' . $taskId . ': ' . $e->getMessage());
			$this->activityLog->error(
				$userId,
				IngestionLog::STEP_PERSIST,
				'Failed to save extraction for task #' . $taskId . ': ' . $e->getMessage(),
				$this->describeParseFailure($map->getMessageId(), (string)$e, $text),
			);
			$this->setMessageStatus($message, ProcessedMessage::STATUS_FAILED, $e->getMessage(), ProcessedMessage::FAILURE_VALIDATION);
		}
	}

	public function handleFailure(Task $task, string $error): void {
		$taskId = (int)$task->getId();
		$map = $this->taskMapMapper->findByTaskId($taskId);
		if ($map === null || $map->getStatus() !== TaskMap::STATUS_PENDING || !$this->taskMapMapper->settle($map->getId(), TaskMap::STATUS_FAILED)) {
			return; // Not ours, or already settled — see handleSuccess.
		}
		$message = $this->processedMessageMapper->findByMessageId($map->getUserId(), $map->getMessageId());
		$this->activityLog->error(
			$map->getUserId(),
			IngestionLog::STEP_LLM_RESPONSE,
			'Extraction task #' . $taskId . ' failed: ' . $error,
			$this->describeFailedTask($task, $error),
		);
		// A failed task may still carry partial output; it is often the clue.
		$output = $task->getOutput();
		$this->setLastResponse(
			$message,
			$output === null || $output === []
				? null
				: (string)json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
		);
		// Nothing was validated, so any slugs or links on the row belong to an
		// earlier run.
		$this->setIssueReasons($message, []);
		$this->setRelatedBookingIds($message, []);
		$this->setMessageStatus($message, ProcessedMessage::STATUS_FAILED, $error, ProcessedMessage::FAILURE_PROVIDER);
	}

	/**
	 * A task that will never report back: Task Processing no longer knows it.
	 *
	 * Recorded as a provider failure, because that is what it is from where the
	 * user stands — the model never answered — and `provider` is the failure
	 * kind whose retry usually works. Without this a lost task would hold one of
	 * the in-flight slots for ever, and enough of them stop the queue dead with
	 * nothing on screen saying why.
	 */
	public function handleLost(TaskMap $map, string $reason): void {
		if ($map->getStatus() !== TaskMap::STATUS_PENDING || !$this->taskMapMapper->settle($map->getId(), TaskMap::STATUS_FAILED)) {
			return; // Already settled — see handleSuccess.
		}
		$message = $this->processedMessageMapper->findByMessageId($map->getUserId(), $map->getMessageId());
		$this->activityLog->error(
			$map->getUserId(),
			IngestionLog::STEP_LLM_RESPONSE,
			'Extraction task #' . $map->getTaskId() . ' was lost: ' . $reason,
		);
		$this->setIssueReasons($message, []);
		$this->setRelatedBookingIds($message, []);
		$this->setMessageStatus($message, ProcessedMessage::STATUS_FAILED, $reason, ProcessedMessage::FAILURE_PROVIDER);
	}

	/**
	 * Build a self-contained, human-readable troubleshooting block for a failed
	 * Task Processing task: the provider error plus everything we sent and got
	 * back (prompt, task metadata, any partial output). Stored in the activity
	 * log's context so the whole failure can be diagnosed from the UI.
	 */
	private function describeFailedTask(Task $task, string $error): string {
		$lines = [
			'Provider error: ' . $error,
			'Task ID: ' . ($task->getId() ?? '—'),
			'Task type: ' . $task->getTaskTypeId(),
			'Status: ' . Task::statusToString($task->getStatus()),
			'Source message: ' . ($task->getCustomId() ?? '—'),
		];

		$scheduledAt = $task->getScheduledAt();
		$endedAt = $task->getEndedAt();
		if ($scheduledAt !== null) {
			$lines[] = 'Scheduled at: ' . $this->formatTimestamp($scheduledAt);
		}
		if ($endedAt !== null) {
			$lines[] = 'Ended at: ' . $this->formatTimestamp($endedAt);
		}

		$input = $task->getInput();
		if (isset($input['input']) && is_string($input['input'])) {
			$lines[] = '';
			$lines[] = '--- Prompt sent to provider ---';
			$lines[] = $input['input'];
		}

		$output = $task->getOutput();
		if ($output !== null && $output !== []) {
			$lines[] = '';
			$lines[] = '--- Partial/raw provider output ---';
			$lines[] = (string)json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		}

		return implode("\n", $lines);
	}

	/**
	 * Troubleshooting block for a response that parsed but whose bookings were
	 * rejected or trimmed: what we refused and why, next to the raw response that
	 * produced it — the pair you need in front of you to tune the prompt.
	 */
	private function describeIssues(string $messageId, ExtractionResult $result, ?string $rawResponse): string {
		$lines = [
			'Kept ' . count($result->bookings) . ' booking(s); dropped ' . $result->droppedCount() . '.',
			'Source message: ' . $messageId,
			'',
			'--- Extraction issues ---',
			$result->describeIssues(),
			'',
			'--- Raw model response ---',
			$rawResponse ?? '(no text returned)',
		];
		return implode("\n", $lines);
	}

	/**
	 * Troubleshooting block for a task that returned text but could not be parsed
	 * into valid bookings: the validation error next to the raw model response,
	 * so the failure is diagnosable without cross-referencing other log rows.
	 */
	private function describeParseFailure(string $messageId, string $error, ?string $rawResponse): string {
		$lines = [
			'Validation error: ' . $error,
			'Source message: ' . $messageId,
			'',
			'--- Raw model response ---',
			$rawResponse ?? '(no text returned)',
		];
		return implode("\n", $lines);
	}

	private function formatTimestamp(int $timestamp): string {
		return gmdate('Y-m-d H:i:s', $timestamp) . ' UTC';
	}

	private function setMessageStatus(?ProcessedMessage $message, string $status, ?string $error, ?string $failureKind = null): void {
		if ($message === null) {
			return;
		}
		$message->setStatus($status);
		$message->setError($error);
		// Cleared on any non-failure outcome so a successful retry does not leave
		// the previous attempt's failure kind behind.
		$message->setFailureKind($failureKind);
		$this->processedMessageMapper->update($message);
	}

	/**
	 * Join the extraction's own notes with the "matches a booking you already
	 * have" report, so the message row carries both.
	 */
	private function combineNotes(?string $issues, AppliedExtraction $applied): ?string {
		$parts = array_filter([
			$issues,
			$applied->related === [] ? null : "Related to bookings you already have:\n" . $applied->describeRelated(),
			$applied->proposed->notes === [] ? null : implode("\n", $applied->proposed->notes),
			$applied->unmatched === [] ? null : implode("\n", $applied->unmatched),
		]);
		return $parts === [] ? null : implode("\n\n", $parts);
	}

	/**
	 * Record what the model actually returned, so the Messages view can show the
	 * response next to the error rather than only the error. Truncated: this is a
	 * diagnostic, not an archive.
	 */
	/**
	 * @param list<string> $reasons
	 */
	private function setIssueReasons(?ProcessedMessage $message, array $reasons): void {
		if ($message === null) {
			return;
		}
		$message->setIssueReasons($reasons === [] ? null : mb_substr(implode(',', $reasons), 0, 255));
	}

	/**
	 * @param list<int> $ids
	 */
	private function setRelatedBookingIds(?ProcessedMessage $message, array $ids): void {
		if ($message === null) {
			return;
		}
		$message->setRelatedBookingIds($ids === [] ? null : mb_substr(implode(',', $ids), 0, 255));
	}

	private function setLastResponse(?ProcessedMessage $message, ?string $response): void {
		if ($message === null) {
			return;
		}
		$message->setLastResponse($response === null ? null : mb_substr($response, 0, self::MAX_RESPONSE_CHARS));
	}
}
