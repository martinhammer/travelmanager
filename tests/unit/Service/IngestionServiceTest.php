<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Exception\ImapException;
use OCA\TravelManager\Exception\ImapMessageException;
use OCA\TravelManager\Imap\IImapClient;
use OCA\TravelManager\Imap\IMailboxSession;
use OCA\TravelManager\Imap\ImapEnvelope;
use OCA\TravelManager\Imap\ImapMessage;
use OCA\TravelManager\Imap\MailboxStatus;
use OCA\TravelManager\Service\AttachmentService;
use OCA\TravelManager\Service\ConfigService;
use OCA\TravelManager\Service\Dto\AttachmentRecord;
use OCA\TravelManager\Service\Dto\AttachmentText;
use OCA\TravelManager\Service\Dto\CursorState;
use OCA\TravelManager\Service\ExtractionQueue;
use OCA\TravelManager\Service\IngestionLogger;
use OCA\TravelManager\Service\IngestionService;
use OCA\TravelManager\Service\MailboxCursor;
use OCA\TravelManager\Service\UserSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Reading the mailbox. Since the extraction queue landed, ingestion only *stores*
 * new mail as queued and hands over to ExtractionQueue — it never talks to the
 * model itself. The scheduling tests moved to ExtractionQueueTest with the code.
 */
final class IngestionServiceTest extends TestCase {
	private ConfigService&MockObject $configService;
	private IImapClient&MockObject $imapClient;
	private ProcessedMessageMapper&MockObject $processedMessageMapper;
	private ExtractionQueue&MockObject $queue;
	private AttachmentService&MockObject $attachments;
	/** What the attachment service returns; a test changes it before ingesting. */
	private AttachmentText $attachmentText;
	private IngestionService $service;

	/** @var array<int, ImapMessage|\Throwable> the mailbox, by UID; a Throwable is a message that cannot be read */
	private array $mailbox = [];
	private int $uidValidity = 1;
	/** Extra UIDs a listing answers with, as `n:*` does. */
	private array $listedAnyway = [];
	/** @var list<int> UIDs whose body was downloaded */
	private array $downloaded = [];
	/** @var list<string> Message-IDs in the ledger */
	private array $ledger = [];
	/** @var list<ProcessedMessage> */
	private array $inserted = [];
	private ?CursorState $cursor = null;
	private ?int $backlog = null;
	private int $waiting = 0;
	private int $perRun = 20;

	protected function setUp(): void {
		parent::setUp();
		$this->configService = $this->createMock(ConfigService::class);
		$this->imapClient = $this->createMock(IImapClient::class);
		$this->processedMessageMapper = $this->createMock(ProcessedMessageMapper::class);
		$this->queue = $this->createMock(ExtractionQueue::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime());
		$this->attachments = $this->createMock(AttachmentService::class);
		$this->attachmentText = new AttachmentText();
		$this->attachments->method('read')->willReturnCallback(fn (): AttachmentText => $this->attachmentText);

		$this->service = new IngestionService(
			$this->configService,
			$this->imapClient,
			$this->processedMessageMapper,
			$this->queue,
			$time,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IngestionLogger::class),
			$this->attachments,
			new MailboxCursor(),
		);
	}

	private function configureUser(): void {
		$this->configService->method('getUserSettings')->willReturn(new UserSettings(
			true, 'imap.example.com', 993, 'ssl', 'travel@example.com', 'INBOX', 15, true,
		));
		$this->configService->method('getImapPassword')->willReturn('secret');
		$this->configService->method('getFetchPerRun')->willReturnCallback(fn (): int => $this->perRun);
		$this->configService->method('getCursor')->willReturnCallback(fn (): ?CursorState => $this->cursor);
		$this->configService->method('startCursor')->willReturnCallback(function (string $userId, CursorState $state): void {
			$this->cursor = $state;
		});
		$this->configService->method('moveCursor')->willReturnCallback(function (string $userId, CursorState $from, CursorState $to): bool {
			if ($this->cursor != $from) {
				return false;
			}
			$this->cursor = $to;
			return true;
		});
		$this->configService->method('setCursorBacklog')->willReturnCallback(function (string $userId, int $messages): void {
			$this->backlog = $messages;
		});
		$this->processedMessageMapper->method('countForUserByStatus')->willReturnCallback(fn (): int => $this->waiting);
		$this->processedMessageMapper->method('findKnownMessageIds')->willReturnCallback(
			fn (string $userId, array $ids): array => array_values(array_intersect($ids, $this->ledger)),
		);
		$this->imapClient->method('open')->willReturnCallback(fn (): IMailboxSession => $this->session());
	}

	/** The mailbox as it is now, behind the interface the real client has. */
	private function session(): IMailboxSession {
		$session = $this->createMock(IMailboxSession::class);
		$session->method('status')->willReturnCallback(fn (): MailboxStatus => new MailboxStatus(
			$this->uidValidity, max([0, ...array_keys($this->mailbox)]) + 1,
		));
		$session->method('uidsAbove')->willReturnCallback(fn (int $after): array => [
			...array_filter(array_keys($this->mailbox), static fn (int $uid): bool => $uid > $after),
			...$this->listedAnyway,
		]);
		$session->method('envelopes')->willReturnCallback(function (array $uids): array {
			$envelopes = [];
			foreach ($uids as $uid) {
				$message = $this->mailbox[$uid] ?? null;
				if ($message !== null) {
					$envelopes[$uid] = $message instanceof ImapMessage
						? new ImapEnvelope($uid, $message->messageId, $message->subject, $message->from, $message->date)
						: new ImapEnvelope($uid, '<' . $uid . '@example.com>', 'Subject ' . $uid, 'KLM <noreply@klm.com>', null);
				}
			}
			return $envelopes;
		});
		$session->method('message')->willReturnCallback(function (int $uid): ?ImapMessage {
			$this->downloaded[] = $uid;
			$message = $this->mailbox[$uid] ?? null;
			if ($message instanceof \Throwable) {
				throw $message;
			}
			return $message;
		});
		$session->expects($this->once())->method('close');
		return $session;
	}

	/** Put messages in the mailbox, with UIDs from 1. */
	private function mailboxHolds(ImapMessage ...$messages): void {
		foreach (array_values($messages) as $i => $message) {
			$this->mailbox[$i + 1] = $message;
		}
	}

	private function fillMailbox(int $from, int $to): void {
		for ($uid = $from; $uid <= $to; $uid++) {
			$this->mailbox[$uid] = $this->message('<' . $uid . '@example.com>');
		}
	}

	/** Let inserts land in the ledger, as they do. */
	private function keepInserts(): void {
		$this->processedMessageMapper->method('insert')->willReturnCallback(function (ProcessedMessage $m): ProcessedMessage {
			$this->inserted[] = $m;
			$this->ledger[] = $m->getMessageId();
			return $m;
		});
	}

	/** @return list<string> */
	private function insertedIds(): array {
		return array_map(static fn (ProcessedMessage $m): string => $m->getMessageId(), $this->inserted);
	}

	private function message(string $messageId): ImapMessage {
		return new ImapMessage($messageId, 1, 1, 'Subject', new \DateTimeImmutable(), 'body');
	}

	private function storedMessage(string $status): ProcessedMessage {
		$record = new ProcessedMessage();
		$record->setUserId('alice');
		$record->setMessageId('<x@example.com>');
		$record->setBodyText('body');
		$record->setStatus($status);
		$record->setAttempts(1);
		return $record;
	}

	public function testSkipsUnconfiguredUser(): void {
		$this->configService->method('getUserSettings')->willReturn(new UserSettings(
			false, '', 993, 'ssl', '', 'INBOX', 15, false,
		));
		$this->imapClient->expects($this->never())->method('open');
		$this->queue->expects($this->never())->method('pump');

		$this->assertSame(0, $this->service->ingestForUser('alice'));
	}

	public function testNewMessagesAreQueuedNotSent(): void {
		$this->configureUser();
		$this->mailboxHolds(
			$this->message('<already@example.com>'),
			$this->message('<fresh@example.com>'),
		);
		$this->ledger = ['<already@example.com>'];

		// Only the new message is stored — as queued, with nothing attempted yet.
		// Sending it is the queue's decision, not the mailbox read's.
		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => $m->getMessageId() === '<fresh@example.com>'
				&& $m->getStatus() === ProcessedMessage::STATUS_QUEUED
				&& $m->getAttempts() === 0
				&& $m->getBodyText() === 'body'));
		$this->queue->expects($this->once())->method('pump');

		$this->assertSame(1, $this->service->ingestForUser('alice'));
	}

	public function testTheSentDateIsStoredInOneTimeZoneWhateverTheSendersIs(): void {
		$this->configureUser();
		$this->keepInserts();
		$sent = static fn (string $id, string $date): ImapMessage => new ImapMessage($id, 1, 1, 'Subject', new \DateTimeImmutable($date), 'body');
		// The second was sent an hour after the first, though its clock says less.
		$this->mailboxHolds($sent('<oslo@example.com>', '2027-03-01T10:00:00+0200'), $sent('<london@example.com>', '2027-03-01T09:00:00+0000'));

		$this->service->ingestForUser('alice');

		$this->assertSame(
			['2027-03-01 08:00:00', '2027-03-01 09:00:00'],
			array_map(static fn (ProcessedMessage $m): ?string => $m->getSentAt()?->format('Y-m-d H:i:s'), $this->inserted),
		);
	}

	public function testAnEmailWithNoReadableTextIsNeverSentToTheModel(): void {
		$this->configureUser();
		$this->mailboxHolds(
			new ImapMessage('<empty@example.com>', 1, 1, 'Fwd: Booking', new \DateTimeImmutable(), '', null, "0 multipart/mixed\n1 text/plain, 2 bytes"),
		);

		// Recorded as our failure rather than queued: the model would answer an
		// empty prompt with a confident "no booking" and hide the fault.
		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => $m->getStatus() === ProcessedMessage::STATUS_FAILED
				&& $m->getFailureKind() === ProcessedMessage::FAILURE_NO_TEXT
				&& str_contains((string)$m->getError(), '1 text/plain, 2 bytes')
				&& $m->getAttempts() === 0));

		$this->assertSame(0, $this->service->ingestForUser('alice'));
	}

	public function testAttachmentsAreReadOnlyForNewMail(): void {
		$this->configureUser();
		$this->mailboxHolds($this->message('<already@example.com>'));
		$this->ledger = ['<already@example.com>'];

		// Downloading PDFs of mail already processed would fetch the same files on
		// every run.
		$this->attachments->expects($this->never())->method('read');

		$this->service->ingestForUser('alice');
	}

	/** "Your ticket is attached": the body says nothing, the PDF says everything. */
	public function testABlankBodyWithAReadablePdfIsSentToTheModel(): void {
		$this->configureUser();
		$this->mailboxHolds(
			new ImapMessage('<ticket@example.com>', 1, 1, 'Your ticket', new \DateTimeImmutable(), ''),
		);
		$section = "--- ATTACHMENT: ticket.pdf (PDF, 1 page) ---\nMH1204 06:40\t07:45";
		$this->attachmentText = new AttachmentText(
			[$section],
			[new AttachmentRecord('ticket.pdf', AttachmentRecord::OUTCOME_READ, 1, 1, 22)],
		);

		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => $m->getStatus() === ProcessedMessage::STATUS_QUEUED
				&& $m->getBodyText() === $section
				&& str_contains((string)$m->getAttachments(), '"outcome":"read"')));

		$this->assertSame(1, $this->service->ingestForUser('alice'));
	}

	public function testABlankBodyWithOnlyAnUnreadablePdfIsStillNoText(): void {
		$this->configureUser();
		$this->mailboxHolds(
			new ImapMessage('<scan@example.com>', 1, 1, 'Your ticket', new \DateTimeImmutable(), ''),
		);
		$this->attachmentText = new AttachmentText(
			[],
			[new AttachmentRecord('scan.pdf', AttachmentRecord::OUTCOME_NO_TEXT, 1, 1, 0)],
		);

		// The error says why, file by file, and the column keeps the record.
		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => $m->getFailureKind() === ProcessedMessage::FAILURE_NO_TEXT
				&& str_contains((string)$m->getError(), 'scan.pdf: no_text')
				&& str_contains((string)$m->getAttachments(), '"outcome":"no_text"')));

		$this->assertSame(0, $this->service->ingestForUser('alice'));
	}

	public function testAnEmailWithoutPdfsStoresNoAttachmentRecord(): void {
		$this->configureUser();
		$this->mailboxHolds($this->message('<plain@example.com>'));

		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => $m->getAttachments() === null));

		$this->service->ingestForUser('alice');
	}

	public function testMessagesAreQueuedInTheOrderTheMailboxReturnedThem(): void {
		// UIDs go up as mail arrives, so ascending UID order is oldest first. The queue releases by row id, and booking deduplication
		// treats the first email about a booking as the one that creates it.
		$this->configureUser();
		$this->mailboxHolds(
			$this->message('<older@example.com>'),
			$this->message('<newer@example.com>'),
		);

		$inserted = [];
		$this->processedMessageMapper->method('insert')
			->willReturnCallback(static function (ProcessedMessage $m) use (&$inserted): ProcessedMessage {
				$inserted[] = $m->getMessageId();
				return $m;
			});

		$this->assertSame(2, $this->service->ingestForUser('alice'));
		$this->assertSame(['<older@example.com>', '<newer@example.com>'], $inserted);
	}

	public function testOneMessageThatCannotBeStoredDoesNotStopTheRest(): void {
		// It is not written, so it is tried again next run; everything after it
		// in the window is stored now, and the queue still gets its turn.
		$this->configureUser();
		$this->mailboxHolds(
			$this->message('<broken@example.com>'),
			$this->message('<fine@example.com>'),
		);
		$inserted = [];
		$this->processedMessageMapper->method('insert')
			->willReturnCallback(static function (ProcessedMessage $m) use (&$inserted): ProcessedMessage {
				if ($m->getMessageId() === '<broken@example.com>') {
					throw new \RuntimeException('Data too long for column');
				}
				$inserted[] = $m->getMessageId();
				return $m;
			});
		$this->queue->expects($this->once())->method('pump');

		$this->assertSame(1, $this->service->ingestForUser('alice'));
		$this->assertSame(['<fine@example.com>'], $inserted);
	}

	public function testAMessageAnotherReadStoredFirstIsSkippedQuietly(): void {
		// Cron and "Read mailbox now" can both pass the dedup check; the second
		// insert then hits the unique key, which means the message *is* stored.
		$this->configureUser();
		$this->mailboxHolds($this->message('<raced@example.com>'));
		$duplicate = $this->createMock(DbException::class);
		$duplicate->method('getReason')->willReturn(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->processedMessageMapper->method('insert')->willThrowException($duplicate);
		$this->queue->expects($this->once())->method('pump');

		$this->assertSame(0, $this->service->ingestForUser('alice'));
	}

	public function testThePdfBreadcrumbIsClearedOnceTheMessageIsStoredOrHasFailed(): void {
		$this->configureUser();
		$this->mailboxHolds(
			$this->message('<stored@example.com>'),
			$this->message('<failed@example.com>'),
		);
		$this->processedMessageMapper->method('insert')
			->willReturnCallback(static function (ProcessedMessage $m): ProcessedMessage {
				if ($m->getMessageId() === '<failed@example.com>') {
					throw new \RuntimeException('connection lost');
				}
				return $m;
			});
		// A failure PHP survived is not the crash the breadcrumb guards against.
		$this->attachments->expects($this->exactly(2))->method('finish')->with('alice');

		$this->service->ingestForUser('alice');
	}

	public function testEmailTextIsFittedToItsColumns(): void {
		$this->configureUser();
		$message = new ImapMessage(
			'<long@example.com>', 1, 1, str_repeat('Itinerary ', 40), new \DateTimeImmutable(), "Body\0 text",
		);
		$this->mailboxHolds($message);

		$this->processedMessageMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ProcessedMessage $m) => mb_strlen((string)$m->getSubject()) === 255
				&& $m->getBodyText() === 'Body text'));

		$this->service->ingestForUser('alice');
	}

	/* -------------------------------------------------------------- cursor */

	public function testAnExistingUserIsMovedOverWithNoGaps(): void {
		// A ledger from before the cursor existed: the old window missed 1, 2 and 5.
		$this->configureUser();
		$this->keepInserts();
		$this->fillMailbox(1, 6);
		$this->ledger = ['<3@example.com>', '<4@example.com>', '<6@example.com>'];

		$this->assertSame(3, $this->service->ingestForUser('alice'));

		$this->assertSame(['<1@example.com>', '<2@example.com>', '<5@example.com>'], $this->insertedIds());
		// The main saving: nothing already known is ever downloaded.
		$this->assertSame([1, 2, 5], $this->downloaded);
		$this->assertSame(6, $this->cursor?->uid);
		$this->assertSame(0, $this->backlog);
	}

	public function testAnUpToDateMailboxIsNotEvenListed(): void {
		$this->configureUser();
		$this->fillMailbox(1, 3);
		$this->cursor = new CursorState($this->fingerprint(), 1, 3);
		$this->listedAnyway = [4];

		$this->assertSame(0, $this->service->ingestForUser('alice'));
		$this->assertSame(3, $this->cursor->uid);
	}

	public function testAServerAnsweringWithItsLastMessageAnywayChangesNothing(): void {
		$this->configureUser();
		$this->keepInserts();
		$this->fillMailbox(1, 1);
		// UID 3 was here and is deleted, so the mailbox does not look up to date.
		$this->mailbox[4] = $this->message('<4@example.com>');
		$this->cursor = new CursorState($this->fingerprint(), 1, 3);
		$this->listedAnyway = [1, 3];

		$this->service->ingestForUser('alice');

		$this->assertSame(['<4@example.com>'], $this->insertedIds());
		$this->assertSame(4, $this->cursor->uid);
	}

	public function testARunStoresOnlySoManyAndTheNextGoesOn(): void {
		$this->configureUser();
		$this->keepInserts();
		$this->fillMailbox(1, 5);
		$this->perRun = 2;

		$this->service->ingestForUser('alice');
		$this->assertSame(2, $this->cursor?->uid);
		$this->assertSame(3, $this->backlog);

		$this->service->ingestForUser('alice');
		$this->service->ingestForUser('alice');
		$this->assertSame([1, 2, 3, 4, 5], $this->downloaded);
		$this->assertSame(5, $this->cursor?->uid);
		$this->assertSame(0, $this->backlog);
	}

	public function testARunLooksAtOnlySoManyKnownMessages(): void {
		$this->configureUser();
		$this->fillMailbox(1, 1100);
		$this->ledger = array_map(static fn (int $uid): string => '<' . $uid . '@example.com>', range(1, 1100));

		$this->service->ingestForUser('alice');

		$this->assertSame(1000, $this->cursor?->uid);
		$this->assertSame(100, $this->backlog);
		$this->assertSame([], $this->downloaded);
	}

	public function testNothingIsStoredWhileTheModelIsFarBehind(): void {
		$this->configureUser();
		$this->fillMailbox(1, 5);
		$this->waiting = IngestionService::QUEUE_AHEAD;
		$this->processedMessageMapper->expects($this->never())->method('insert');
		$this->queue->expects($this->once())->method('pump');

		$this->assertSame(0, $this->service->ingestForUser('alice'));
		$this->assertSame(0, $this->cursor?->uid);
		$this->assertSame(5, $this->backlog);
	}

	public function testAnUnreadableMessageHoldsTheCursorThenIsRecordedAndPassed(): void {
		$this->configureUser();
		$this->keepInserts();
		$this->fillMailbox(1, 3);
		$this->mailbox[2] = new ImapMessageException('FETCH refused');

		$this->service->ingestForUser('alice');
		$this->assertSame(['<1@example.com>', '<3@example.com>'], $this->insertedIds());
		$this->assertSame(1, $this->cursor?->uid);

		$this->service->ingestForUser('alice');
		$this->assertSame(1, $this->cursor?->uid);
		$this->assertCount(2, $this->inserted);

		$this->service->ingestForUser('alice');
		$this->assertSame(3, $this->cursor?->uid);
		$this->assertCount(3, $this->inserted);
		$given = $this->inserted[2];
		$this->assertSame('<2@example.com>', $given->getMessageId());
		$this->assertSame(ProcessedMessage::STATUS_FAILED, $given->getStatus());
		$this->assertSame(ProcessedMessage::FAILURE_READ, $given->getFailureKind());
		$this->assertSame('Subject 2', $given->getSubject());
		$this->assertSame(2, $given->getImapUid());
		$this->assertStringContainsString('FETCH refused', (string)$given->getError());
		$this->assertFalse($given->canRetry());
		// Message 3 was stored in the first run and known from then on.
		$this->assertSame([1, 2, 3, 2, 2], $this->downloaded);
	}

	public function testAMessageThatCannotEvenBeRecordedStaysBelowTheCursor(): void {
		$this->configureUser();
		$this->mailboxHolds($this->message('<1@example.com>'));
		$this->cursor = new CursorState($this->fingerprint(), 1, 0, 1, 2);
		$this->processedMessageMapper->method('insert')->willThrowException(new \RuntimeException('disk full'));

		$this->service->ingestForUser('alice');

		$this->assertSame(0, $this->cursor->uid);
	}

	public function testAFailingMailboxLeavesTheCursorWhereItWas(): void {
		// The connection dropped, or UIDVALIDITY changed: about the mailbox, so no
		// message is blamed for it.
		$this->configureUser();
		$this->keepInserts();
		$this->fillMailbox(1, 3);
		$this->mailbox[2] = new ImapException('The mailbox changed (UIDVALIDITY)');
		$this->cursor = $before = new CursorState($this->fingerprint(), 1, 0);
		$this->backlog = 3;
		$this->queue->expects($this->exactly(2))->method('pump');

		try {
			$this->service->ingestForUser('alice');
			$this->fail('The run should have failed');
		} catch (ImapException) {
		}
		$this->assertEquals($before, $this->cursor);
		// Or the user would be due, and the server dialled, on every tick.
		$this->assertSame(0, $this->backlog);

		// The next run finds the new UIDVALIDITY and starts over; what was stored
		// before the failure is known by its Message-ID.
		$this->uidValidity = 2;
		$this->fillMailbox(2, 2);
		$this->service->ingestForUser('alice');
		$this->assertSame(['<1@example.com>', '<2@example.com>', '<3@example.com>'], $this->insertedIds());
		$this->assertEquals(new CursorState($this->fingerprint(), 2, 3), $this->cursor);
	}

	public function testAWipeDuringTheReadIsNotUndone(): void {
		$this->configureUser();
		$this->fillMailbox(1, 2);
		$this->processedMessageMapper->method('insert')->willReturnCallback(function (ProcessedMessage $m): ProcessedMessage {
			$this->cursor = null;
			return $m;
		});

		$this->service->ingestForUser('alice');

		$this->assertNull($this->cursor);
	}

	public function testTheSameEmailTwiceInTheMailboxIsDownloadedOnce(): void {
		$this->configureUser();
		$this->keepInserts();
		$this->mailboxHolds($this->message('<twice@example.com>'), $this->message('<twice@example.com>'));

		$this->assertSame(1, $this->service->ingestForUser('alice'));
		$this->assertSame([1], $this->downloaded);
		$this->assertSame(2, $this->cursor?->uid);
	}

	public function testAFailedReadStillCountsAsARead(): void {
		$this->configService->expects($this->once())->method('setLastReadAt')->with('alice');
		$this->configService->method('getUserSettings')->willReturn(new UserSettings(
			true, 'imap.example.com', 993, 'ssl', 'travel@example.com', 'INBOX', 15, true,
		));
		$this->configService->method('getImapPassword')->willReturn('secret');
		$this->imapClient->method('open')->willThrowException(new ImapException('down'));

		$this->expectException(ImapException::class);
		$this->service->ingestForUser('alice');
	}

	private function fingerprint(): string {
		return MailboxCursor::fingerprint('imap.example.com', 993, 'travel@example.com', 'INBOX');
	}

	public function testRetryQueuesTheMessageAndGivesTheQueueAChance(): void {
		$record = $this->storedMessage(ProcessedMessage::STATUS_FAILED);
		$record->setDiscarded(true);
		$this->processedMessageMapper->method('find')->willReturn($record);

		// One conditional statement, from the status this request read; no
		// second write a pump could be overwritten by.
		$this->processedMessageMapper->expects($this->once())
			->method('requeueForRetry')
			->with(7, 'alice', ProcessedMessage::STATUS_FAILED, $this->isInstanceOf(\DateTime::class))
			->willReturn(true);
		$this->processedMessageMapper->expects($this->never())->method('update');
		$this->queue->expects($this->once())->method('pump');

		$this->service->retryMessage('alice', 7);
	}

	public function testASecondRetryThatLostTheRaceIsRefused(): void {
		// Both requests read `failed`; the other one's requeue landed first.
		$this->processedMessageMapper->method('find')->willReturn($this->storedMessage(ProcessedMessage::STATUS_FAILED));
		$this->processedMessageMapper->method('requeueForRetry')->willReturn(false);
		$this->queue->expects($this->never())->method('pump');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('already waiting');
		$this->service->retryMessage('alice', 7);
	}

	/**
	 * @return list<array{string}>
	 */
	public static function waitingStatuses(): array {
		return [[ProcessedMessage::STATUS_QUEUED], [ProcessedMessage::STATUS_PROCESSING]];
	}

	#[DataProvider('waitingStatuses')]
	public function testRetryRefusesAMessageThatIsAlreadyWaiting(string $status): void {
		// A second attempt while the first is out would put two tasks in flight
		// for one email, and whichever answered last would win.
		$this->processedMessageMapper->method('find')->willReturn($this->storedMessage($status));
		$this->processedMessageMapper->expects($this->never())->method('requeueForRetry');
		$this->queue->expects($this->never())->method('pump');

		$this->expectException(\RuntimeException::class);
		$this->service->retryMessage('alice', 7);
	}
}
