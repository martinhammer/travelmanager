<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Db\TaskMap;
use OCA\TravelManager\Db\TaskMapMapper;
use OCA\TravelManager\Llm\ILlmService;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\Dto\AppliedExtraction;
use OCA\TravelManager\Service\Dto\ExtractionIssue;
use OCA\TravelManager\Service\Dto\ProposedUpdates;
use OCA\TravelManager\Service\Dto\RelatedBooking;
use OCA\TravelManager\Service\ExtractionResultHandler;
use OCA\TravelManager\Service\ExtractionService;
use OCA\TravelManager\Service\IngestionLogger;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Settling a task: the listener and the reconciler can both arrive at one, so
 * only the caller that moves it out of `pending` may write anything.
 */
final class ExtractionResultHandlerTest extends TestCase {
	private const RESPONSE = '{"bookings": [{"type": "flight", "details": {"segments": [{"departureLocal": "2026-07-15T09:30:00"}]}}]}';

	private TaskMapMapper&MockObject $taskMapMapper;
	private ProcessedMessageMapper&MockObject $messageMapper;
	private BookingService&MockObject $bookingService;
	private IngestionLogger&MockObject $activityLog;
	private ExtractionResultHandler $handler;

	protected function setUp(): void {
		$this->activityLog = $this->createMock(IngestionLogger::class);
		$this->taskMapMapper = $this->createMock(TaskMapMapper::class);
		$this->messageMapper = $this->createMock(ProcessedMessageMapper::class);
		$this->bookingService = $this->createMock(BookingService::class);
		$llm = $this->createMock(ILlmService::class);
		$llm->method('readOutputText')->willReturnCallback(static fn (array $output): string => (string)$output['output']);

		$message = new ProcessedMessage();
		$message->setUserId('alice');
		$message->setMessageId('<m@example.com>');
		$message->setStatus(ProcessedMessage::STATUS_PROCESSING);
		$this->messageMapper->method('findByMessageId')->willReturn($message);

		$this->handler = new ExtractionResultHandler(
			$this->taskMapMapper,
			$this->messageMapper,
			new ExtractionService(),
			$this->bookingService,
			$llm,
			$this->createMock(LoggerInterface::class),
			$this->activityLog,
		);
	}

	private function pendingMap(): TaskMap {
		$map = new TaskMap();
		$map->setId(5);
		$map->setTaskId(42);
		$map->setUserId('alice');
		$map->setMessageId('<m@example.com>');
		$map->setStatus(TaskMap::STATUS_PENDING);
		return $map;
	}

	private function failedTask(): Task {
		$task = new Task('core:text2text', ['input' => 'prompt'], 'travelmanager', 'alice', '<m@example.com>');
		$task->setId(42);
		return $task;
	}

	public function testATaskIsClaimedBeforeItsBookingsAreWritten(): void {
		// Settled last, a throw after the bookings committed left the task
		// pending, and the reconciler applied it again: the second pass matched
		// the bookings just written and rewrote the row as "related".
		$this->taskMapMapper->method('findByTaskId')->willReturn($this->pendingMap());
		$order = [];
		$this->taskMapMapper->expects($this->once())
			->method('settle')
			->with(5, TaskMap::STATUS_COMPLETED)
			->willReturnCallback(function () use (&$order): bool {
				$order[] = 'settle';
				return true;
			});
		$this->bookingService->expects($this->once())
			->method('applyExtraction')
			->willReturnCallback(function () use (&$order): AppliedExtraction {
				$order[] = 'apply';
				return new AppliedExtraction(1, []);
			});
		$this->messageMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (ProcessedMessage $m): bool => $m->getStatus() === ProcessedMessage::STATUS_PROCESSED));
		$this->taskMapMapper->expects($this->never())->method('update');

		$this->handler->handleSuccess(42, ['output' => self::RESPONSE]);

		$this->assertSame(['settle', 'apply'], $order);
	}

	private const UNDATED = '{"bookings": [{"type": "flight", "status": "changed", "booking_reference": "K7QX2M", "details": {"segments": []}}]}';

	/** The row as stored after an email with one undated booking, given what looking for it found. */
	private function rowAfterUndated(AppliedExtraction $applied): ProcessedMessage {
		$this->taskMapMapper->method('findByTaskId')->willReturn($this->pendingMap());
		$this->taskMapMapper->method('settle')->willReturn(true);
		$this->bookingService->expects($this->once())->method('applyExtraction')
			->with('alice', '<m@example.com>', [], $this->countOf(1))
			->willReturn($applied);
		$stored = null;
		$this->messageMapper->expects($this->once())->method('update')
			->willReturnCallback(static function (ProcessedMessage $m) use (&$stored): ProcessedMessage {
				return $stored = $m;
			});
		$this->handler->handleSuccess(42, ['output' => self::UNDATED]);
		self::assertInstanceOf(ProcessedMessage::class, $stored);
		return $stored;
	}

	public function testAFollowUpWhoseBookingIsNotFoundIsUnmatchedNotAProblem(): void {
		$row = $this->rowAfterUndated(new AppliedExtraction(0, [], [], ['This email changes a booking.']));

		$this->assertSame(ProcessedMessage::STATUS_UNMATCHED, $row->getStatus());
		$this->assertSame('This email changes a booking.', $row->getError());
		$this->assertNull($row->getIssueReasons());
		$this->assertNull($row->getFailureKind());
	}

	public function testAnUndatedBookingTheAppCouldNotReadStillAsksForAttention(): void {
		$issue = new ExtractionIssue(ExtractionIssue::REASON_MISSING_DEPARTURE, 'no dates', true);
		$row = $this->rowAfterUndated(new AppliedExtraction(0, [], [$issue]));

		$this->assertSame(ProcessedMessage::STATUS_DROPPED, $row->getStatus());
		$this->assertSame('missing_departure', $row->getIssueReasons());
		$this->assertStringContainsString('no dates', (string)$row->getError());
	}

	public function testAnUndatedFollowUpOfABookingTheUserHasIsRelated(): void {
		$row = $this->rowAfterUndated(new AppliedExtraction(0, [new RelatedBooking(12, 'matches', 'identifier', true)]));

		$this->assertSame(ProcessedMessage::STATUS_RELATED, $row->getStatus());
		$this->assertSame('12', $row->getRelatedBookingIds());
	}

	public function testAnEmailAboutAKnownBookingIsAWarningOnlyWhenItNeedsALook(): void {
		$sure = new RelatedBooking(12, 'matches', 'identifier', true);
		$possible = new RelatedBooking(13, 'may duplicate', 'possible', false);
		$cases = [
			[new AppliedExtraction(0, [$sure], [], [], new ProposedUpdates(1)), 'info'],
			[new AppliedExtraction(0, [$sure]), 'info'],
			[new AppliedExtraction(0, [$sure], [], [], new ProposedUpdates(0, ['could not find'], true)), 'warning'],
			[new AppliedExtraction(1, [$possible]), 'warning'],
		];
		$this->taskMapMapper->method('findByTaskId')->willReturnCallback(fn () => $this->pendingMap());
		$this->taskMapMapper->method('settle')->willReturn(true);
		$this->bookingService->method('applyExtraction')->willReturnOnConsecutiveCalls(...array_column($cases, 0));
		$levels = [];
		foreach (['info', 'warning'] as $level) {
			$this->activityLog->method($level)->willReturnCallback(static function (string $user, string $step, string $message) use ($level, &$levels): void {
				if (str_contains($message, 'you already have')) {
					$levels[] = $level;
				}
			});
		}

		foreach ($cases as $_) {
			$this->handler->handleSuccess(42, ['output' => self::UNDATED]);
		}

		$this->assertSame(array_column($cases, 1), $levels);
	}

	public function testATaskAnotherCallerSettledFirstWritesNothing(): void {
		// Both loaded it while it was pending; the other one's claim landed first.
		$this->taskMapMapper->method('findByTaskId')->willReturn($this->pendingMap());
		$this->taskMapMapper->method('settle')->willReturn(false);
		$this->bookingService->expects($this->never())->method('applyExtraction');
		$this->messageMapper->expects($this->never())->method('update');

		$this->handler->handleSuccess(42, ['output' => self::RESPONSE]);
	}

	public function testATaskAlreadySettledIsNotClaimedAgain(): void {
		$map = $this->pendingMap();
		$map->setStatus(TaskMap::STATUS_COMPLETED);
		$this->taskMapMapper->method('findByTaskId')->willReturn($map);
		$this->taskMapMapper->expects($this->never())->method('settle');
		$this->bookingService->expects($this->never())->method('applyExtraction');

		$this->handler->handleSuccess(42, ['output' => self::RESPONSE]);
	}

	public function testAFailureIsRecordedOnlyByTheCallerThatSettlesIt(): void {
		$this->taskMapMapper->method('findByTaskId')->willReturn($this->pendingMap());
		$this->taskMapMapper->expects($this->once())
			->method('settle')
			->with(5, TaskMap::STATUS_FAILED)
			->willReturn(false);
		$this->messageMapper->expects($this->never())->method('update');

		$this->handler->handleFailure($this->failedTask(), 'provider error');
	}

	public function testAFailureMarksTheMessageFailed(): void {
		$this->taskMapMapper->method('findByTaskId')->willReturn($this->pendingMap());
		$this->taskMapMapper->method('settle')->willReturn(true);
		$this->messageMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (ProcessedMessage $m): bool => $m->getStatus() === ProcessedMessage::STATUS_FAILED
				&& $m->getFailureKind() === ProcessedMessage::FAILURE_PROVIDER));

		$this->handler->handleFailure($this->failedTask(), 'provider error');
	}

	public function testALostTaskIsRecordedOnlyByTheCallerThatSettlesIt(): void {
		$this->taskMapMapper->expects($this->once())
			->method('settle')
			->with(5, TaskMap::STATUS_FAILED)
			->willReturn(false);
		$this->messageMapper->expects($this->never())->method('update');

		$this->handler->handleLost($this->pendingMap(), 'gone');
	}
}
