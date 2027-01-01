<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Db\ColumnText;
use OCA\TravelManager\Db\IngestionLog;
use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Exception\ImapException;
use OCA\TravelManager\Exception\ImapMessageException;
use OCA\TravelManager\Imap\IImapClient;
use OCA\TravelManager\Imap\IMailboxSession;
use OCA\TravelManager\Imap\ImapConnection;
use OCA\TravelManager\Imap\ImapEnvelope;
use OCA\TravelManager\Imap\ImapMessage;
use OCA\TravelManager\Service\Dto\AttachmentRecord;
use OCA\TravelManager\Service\Dto\QueueCapacity;
use OCA\TravelManager\Service\Dto\ReadPlan;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use Psr\Log\LoggerInterface;

/**
 * Per-user ingestion: connect to the dedicated travel mailbox (read-only), go on
 * from where the last run stopped ({@see MailboxCursor}), dedup against the app
 * database by envelope (V6) before any body is downloaded, and **queue** each new message for
 * extraction. It does not send anything to the model itself: {@see ExtractionQueue}
 * releases queued messages under the admin's in-flight cap and hourly budget, so
 * how much mail a run reads never decides how hard we lean on the provider. The
 * extraction result is handled asynchronously by the task event listeners (V5).
 * Runs in system context on behalf of $userId (V4).
 */
class IngestionService {
	/**
	 * With this many of a user's messages waiting for the model, no more mail is
	 * stored. Keeps a first read of a large mailbox from parking thousands of
	 * bodies in the table long before the model can take them.
	 */
	public const QUEUE_AHEAD = 100;
	private const ENVELOPE_CHUNK = 200;
	/** Most messages looked at in one run. Known mail costs only its headers. */
	private const EXAMINE_BUDGET = 1000;
	/** Runs in which one message may fail before it is recorded and passed. */
	private const GIVE_UP_AFTER = 3;

	public function __construct(
		private ConfigService $configService,
		private IImapClient $imapClient,
		private ProcessedMessageMapper $processedMessageMapper,
		private ExtractionQueue $queue,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private IngestionLogger $activityLog,
		private AttachmentService $attachmentService,
		private MailboxCursor $cursor,
	) {
	}

	/**
	 * Read what is new in the mailbox, queue it, then give the queue a chance to
	 * send. How far it gets in one run is bounded; the cursor remembers where to
	 * go on.
	 *
	 * @return int number of new messages queued for extraction
	 */
	public function ingestForUser(string $userId): int {
		// On starting, not on success: a server that fails is tried again at the
		// user's interval, not on every tick.
		$this->configService->setLastReadAt($userId, $this->timeFactory->getTime());

		$settings = $this->configService->getUserSettings($userId);
		if (!$settings->isConnectable()) {
			$this->logger->debug('Travel Manager: user ' . $userId . ' has no usable IMAP connection, skipping');
			$this->activityLog->warning(
				$userId,
				IngestionLog::STEP_CONNECT,
				'Mailbox connection is not fully configured — set the IMAP host, username, app password and a mailbox/folder (e.g. INBOX), then save',
			);
			return 0;
		}

		$password = $this->configService->getImapPassword($userId);
		if ($password === null) {
			$this->activityLog->warning($userId, IngestionLog::STEP_CONNECT, 'No IMAP password stored — cannot connect');
			return 0;
		}

		$connection = new ImapConnection(
			$settings->imapHost,
			$settings->imapPort,
			$settings->imapSecurity,
			$settings->imapUser,
			$password,
			$settings->mailbox,
		);

		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_CONNECT,
			'Connecting to ' . $settings->imapUser . '@' . $settings->imapHost . ':' . $settings->imapPort
				. ' (' . $settings->imapSecurity . ') mailbox "' . $settings->mailbox . '"',
		);

		try {
			$session = $this->imapClient->open($connection);
			try {
				return $this->readMailbox($userId, $connection, $session);
			} finally {
				$session->close();
			}
		} catch (\Throwable $e) {
			$this->activityLog->error($userId, IngestionLog::STEP_FETCH, 'Failed to read mailbox: ' . $e->getMessage());
			// A known backlog makes the user due on every tick. Forgotten until a
			// read works again, so a failing server is left alone for the interval.
			$this->configService->setCursorBacklog($userId, 0);
			throw $e;
		} finally {
			// Whatever happened above, what *was* queued gets its chance to go.
			$this->release($userId);
		}
	}

	private function readMailbox(string $userId, ImapConnection $connection, IMailboxSession $session): int {
		$plan = $this->cursor->plan(
			$this->configService->getCursor($userId),
			MailboxCursor::fingerprint($connection->host, $connection->port, $connection->user, $connection->mailbox),
			$session->status(),
		);
		$state = $plan->state;
		if ($plan->action === ReadPlan::START) {
			$this->configService->startCursor($userId, $state);
		}

		$uids = $plan->action === ReadPlan::UP_TO_DATE ? [] : $session->uidsAbove($state->uid);
		// `n:*` always names the last message, even one below n, so a server can
		// answer with mail that was not asked for.
		$uids = array_values(array_unique(array_filter($uids, static fn (int $uid): bool => $uid > $state->uid)));
		// Lowest first is a contract: the cursor moves over them in this order, and
		// the first email about a booking has to be stored before the later ones.
		sort($uids);

		$this->logPlan($userId, $plan, count($uids));
		if ($uids === []) {
			$this->configService->setCursorBacklog($userId, 0);
			return 0;
		}

		$waiting = $this->processedMessageMapper->countForUserByStatus($userId, ProcessedMessage::STATUS_QUEUED);
		if ($waiting >= self::QUEUE_AHEAD) {
			$this->configService->setCursorBacklog($userId, count($uids));
			$this->activityLog->info(
				$userId,
				IngestionLog::STEP_FETCH,
				$waiting . ' messages are waiting for the model; more mail is read as they go',
			);
			return 0;
		}

		/** @var array<int, bool> $outcomes settled (true) or failed (false), by UID */
		$outcomes = [];
		/** @var array<int, array{ImapEnvelope, \Throwable}> $failures */
		$failures = [];
		$limit = $this->configService->getFetchPerRun();
		$known = $stored = $queued = 0;

		foreach (array_chunk(array_slice($uids, 0, self::EXAMINE_BUDGET), self::ENVELOPE_CHUNK) as $chunk) {
			$envelopes = $session->envelopes($chunk);
			$ledger = array_fill_keys($this->processedMessageMapper->findKnownMessageIds(
				$userId,
				array_values(array_map(static fn (ImapEnvelope $e): string => $e->messageId, $envelopes)),
			), true);

			foreach ($chunk as $uid) {
				$envelope = $envelopes[$uid] ?? null;
				if ($envelope === null) {
					$outcomes[$uid] = true; // Deleted since it was listed.
					continue;
				}
				if (isset($ledger[$envelope->messageId])) {
					$outcomes[$uid] = true;
					$known++;
					continue;
				}
				if ($stored >= $limit) {
					break 2;
				}

				// One message that cannot be read or stored costs that message,
				// never the rest of the read. It holds the cursor, so it is tried
				// again next run, but everything after it is stored now.
				try {
					$message = $session->message($uid);
					if ($message !== null) {
						if ($this->enqueue($userId, $connection, $message)) {
							$queued++;
						}
						$stored++;
						// The same email can be in the mailbox twice.
						$ledger[$envelope->messageId] = true;
					}
					$outcomes[$uid] = true;
				} catch (DbException $e) {
					if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						// A concurrent read (cron and "Read mailbox now") stored it
						// first. That is the outcome we wanted.
						$outcomes[$uid] = true;
						$known++;
						continue;
					}
					$outcomes[$uid] = false;
					$failures[$uid] = [$envelope, $e];
					$this->logFailure($userId, $envelope, $e);
				} catch (\Throwable $e) {
					if ($e instanceof ImapException && !$e instanceof ImapMessageException) {
						throw $e; // The mailbox, not the message.
					}
					$outcomes[$uid] = false;
					$failures[$uid] = [$envelope, $e];
					$this->logFailure($userId, $envelope, $e);
				}
			}
		}

		$advance = $this->cursor->advance($state, $outcomes, self::GIVE_UP_AFTER);
		if ($advance->giveUp !== null && isset($failures[$advance->giveUp])) {
			[$envelope, $error] = $failures[$advance->giveUp];
			if ($this->giveUp($userId, $connection, $state->uidValidity, $envelope, $error)) {
				$outcomes[$advance->giveUp] = true;
				$advance = $this->cursor->advance($state, $outcomes, self::GIVE_UP_AFTER);
			}
		}

		$left = count($uids) - count($outcomes);
		if ($this->configService->moveCursor($userId, $state, $advance->state)) {
			$this->configService->setCursorBacklog($userId, $left);
		} else {
			$this->activityLog->info(
				$userId,
				IngestionLog::STEP_FETCH,
				'The reading position was changed during this read (by a wipe, a restore or another read), so it was left as it is',
			);
		}

		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_DEDUP,
			'Looked at ' . count($outcomes) . ' message(s): ' . $known . ' already known, ' . $stored . ' stored, '
				. count($failures) . ' failed; ' . $left . ' left for the next run',
		);
		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_SCHEDULE,
			'Queued ' . $queued . ' new message(s) for extraction',
		);
		return $queued;
	}

	private function logPlan(string $userId, ReadPlan $plan, int $count): void {
		$message = match ($plan->reason) {
			ReadPlan::REASON_FIRST_READ => 'First read of this mailbox: ' . $count . ' message(s) to look at',
			ReadPlan::REASON_MAILBOX_CHANGED => 'The mailbox settings changed: reading it from the start, known mail is skipped; '
				. $count . ' message(s) to look at',
			ReadPlan::REASON_UIDVALIDITY_CHANGED => 'The mailbox was reset by the server (UIDVALIDITY changed): reading it again, known mail is skipped; '
				. $count . ' message(s) to look at',
			null => $count === 0 ? 'No new mail' : $count . ' message(s) to look at',
		};
		$this->activityLog->info($userId, IngestionLog::STEP_FETCH, $message);
	}

	private function logFailure(string $userId, ImapEnvelope $envelope, \Throwable $e): void {
		$this->logger->error(
			'Travel Manager: could not store message ' . $envelope->messageId . ' for ' . $userId . ': ' . $e->getMessage(),
			['exception' => $e],
		);
		$this->activityLog->error(
			$userId,
			IngestionLog::STEP_FETCH,
			'Could not store message, skipped for this run (it is tried again next time): ' . $this->describe($envelope)
				. ' — ' . $e->getMessage(),
		);
	}

	/**
	 * Record a message that keeps failing by its headers alone, so the cursor can
	 * pass it and the user can see what was skipped.
	 *
	 * @return bool whether it is in the ledger now
	 */
	private function giveUp(string $userId, ImapConnection $connection, int $uidValidity, ImapEnvelope $envelope, \Throwable $error): bool {
		$record = $this->newRecord($userId, $connection, $envelope, $uidValidity);
		$record->setStatus(ProcessedMessage::STATUS_FAILED);
		$record->setFailureKind(ProcessedMessage::FAILURE_READ);
		$record->setError(ColumnText::clean($error->getMessage() . "\n\nThis email could not be read and was skipped."));
		try {
			$this->processedMessageMapper->insert($record);
		} catch (\Throwable $e) {
			if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return true;
			}
			$this->logFailure($userId, $envelope, $e);
			return false;
		}
		$this->activityLog->warning(
			$userId,
			IngestionLog::STEP_FETCH,
			'Gave up on a message that failed in ' . self::GIVE_UP_AFTER . ' reads: ' . $this->describe($envelope),
		);
		return true;
	}

	private function enqueue(string $userId, ImapConnection $connection, ImapMessage $message): bool {
		try {
			return $this->store($userId, $connection, $message);
		} finally {
			// Reached unless PHP itself died, which is the one case the PDF
			// breadcrumb exists for — so it is left for the next run only then.
			$this->attachmentService->finish($userId);
		}
	}

	private function store(string $userId, ImapConnection $connection, ImapMessage $message): bool {
		// The row is the dedup record *and* the queue entry: written before anything
		// is sent, so a re-run never ingests the same message twice however long it
		// waits. The body is retained because the queue sends from it — and so the
		// extraction can be re-run later without going back to IMAP (a message may
		// be gone from the mailbox, and UIDVALIDITY may have rolled).
		$record = $this->newRecord($userId, $connection, $message, $message->uidValidity);
		// Some booking emails say only "your ticket is attached"; the PDFs' text
		// goes to the model under a heading each, and what was or was not read
		// is recorded per file.
		$attachments = $this->attachmentService->read($userId, $connection, $message);
		$text = ColumnText::clean(MessageText::assemble($message->textBody, $attachments->sections));
		$record->setBodyText($text);
		$record->setAttachments(AttachmentRecord::encodeList($attachments->records));

		// An empty prompt is answered "no booking" with full confidence, which
		// reads as the model's judgement rather than our failure to read the
		// email. Record it as what it is, with the MIME tree to diagnose it by.
		if (trim($text) === '') {
			$error = 'No readable text was found in this email, so it was not sent to the model.';
			if ($message->structure !== null) {
				$error .= "\n\nMIME structure:\n" . $message->structure;
			}
			if ($attachments->records !== []) {
				$error .= "\n\nPDF attachments:\n" . implode("\n", array_map(
					static fn (AttachmentRecord $r): string => ($r->filename ?? '(no name)') . ': ' . $r->outcome,
					$attachments->records,
				));
			}
			$record->setStatus(ProcessedMessage::STATUS_FAILED);
			$record->setFailureKind(ProcessedMessage::FAILURE_NO_TEXT);
			$record->setError($error);
			$this->processedMessageMapper->insert($record);
			$this->activityLog->warning(
				$userId,
				IngestionLog::STEP_FETCH,
				'No readable text in message, not sent to the model: ' . $this->describe($message),
				$message->structure,
			);
			return false;
		}

		$record->setStatus(ProcessedMessage::STATUS_QUEUED);
		$this->processedMessageMapper->insert($record);

		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_SCHEDULE,
			'Queued for extraction: ' . $this->describe($message),
		);
		return true;
	}

	/**
	 * A ledger row with what the headers say. Everything that came from the email
	 * is fitted to its column: a value the database refuses is not a booking
	 * problem, and used to stop the read here. The Message-ID is the exception —
	 * it is the dedup key, so the IMAP layer makes it fit without cutting it
	 * (MessageId::key).
	 */
	private function newRecord(string $userId, ImapConnection $connection, ImapMessage|ImapEnvelope $message, int $uidValidity): ProcessedMessage {
		$record = new ProcessedMessage();
		$record->setUserId($userId);
		$record->setMailbox((string)ColumnText::fit($connection->mailbox));
		$record->setMessageId($message->messageId);
		$record->setUidValidity($uidValidity);
		$record->setImapUid($message->uid);
		$record->setSubject($message->subject === '' ? null : ColumnText::fit($message->subject));
		// A display label, not a parseable header, so cutting it costs nothing.
		$record->setSender(ColumnText::fit($message->from));
		// The column has no time zone, so every sender's is put in the same one: which
		// of two emails is the later decides what an update may change.
		$record->setSentAt($message->date === null ? null : \DateTime::createFromImmutable($message->date->setTimezone(new \DateTimeZone('UTC'))));
		$record->setAttempts(0);
		$record->setProcessedAt($this->timeFactory->getDateTime());
		return $record;
	}

	/**
	 * Re-run the extraction for an already-ingested message, using the retained
	 * body. Deliberately bypasses the dedup check — the message is processed by
	 * definition; that is the whole point.
	 *
	 * Goes through the queue like a first attempt: a retry is a real request to
	 * the provider, and counts against the same limits. It is sent at once when a
	 * slot is free, and waits its turn — visibly, as `queued` — when not.
	 *
	 * @throws \RuntimeException when the body was not retained, so there is
	 *                           nothing to re-extract, or when the message is
	 *                           already waiting for the model
	 */
	public function retryMessage(string $userId, int $id): void {
		$record = $this->processedMessageMapper->find($id, $userId);
		if (!$record->canRetry()) {
			throw new \RuntimeException('The email body for this message was not retained, so it cannot be re-extracted');
		}
		// A second attempt while the first is still out would put two tasks in
		// flight for one email, and whichever answered last would win.
		if ($record->getStatus() === ProcessedMessage::STATUS_QUEUED || $record->getStatus() === ProcessedMessage::STATUS_PROCESSING) {
			throw new \RuntimeException('This message is already waiting for the model');
		}

		// Conditional on the status read above, so two requests that both read
		// it cannot both queue an attempt. What it resets: the previous attempt's
		// error, issues and links describe a response we are about to replace;
		// and re-running is how the user says they think it can work after all,
		// so a discard cannot survive it — the outcome of this attempt is
		// unknown, and a failure the user has not seen yet must be able to ask
		// for attention.
		if (!$this->processedMessageMapper->requeueForRetry($id, $userId, $record->getStatus(), $this->timeFactory->getDateTime())) {
			throw new \RuntimeException('This message is already waiting for the model');
		}

		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_SCHEDULE,
			'Queued for retry (attempt ' . ($record->getAttempts() + 1) . '): ' . $this->describeRecord($record),
		);

		$this->release($userId);
	}

	/**
	 * Record, or take back, the user's decision to discard a ledger row.
	 *
	 * The counterpart of a booking's review state: `status` keeps saying what the
	 * pipeline observed, and this says whether the user still wants to be asked
	 * about it. Not a delete — the row is the dedup key, so removing it would only
	 * have the next mailbox read ingest the same email into the same dead end.
	 *
	 * Allowed on any row rather than only the failed ones. It is a no-op for the
	 * attention count anywhere else, and the alternative is a rule the API has to
	 * explain and the UI has to duplicate; the button is offered only where it
	 * does something.
	 */
	public function discardMessage(string $userId, int $id, bool $discarded): ProcessedMessage {
		$record = $this->processedMessageMapper->find($id, $userId);
		$record->setDiscarded($discarded);
		$this->processedMessageMapper->update($record);

		// persist, not schedule: this writes stored state and starts nothing.
		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_PERSIST,
			($discarded ? 'Discarded ' : 'Restored ') . $this->describeRecord($record),
		);

		return $record;
	}

	/**
	 * Give the queue a chance to send, then tell this user about anything of
	 * theirs still waiting — and *why*, since "queued" with no reason reads like
	 * something stuck. Silent when nothing waits.
	 */
	private function release(string $userId): void {
		$capacity = $this->queue->pump();
		$waiting = $this->processedMessageMapper->countForUserByStatus($userId, ProcessedMessage::STATUS_QUEUED);
		if ($waiting === 0) {
			return;
		}
		$this->activityLog->info(
			$userId,
			IngestionLog::STEP_SCHEDULE,
			$waiting . ' message(s) waiting to be sent to the model: ' . $this->describeWait($capacity),
		);
	}

	private function describeWait(?QueueCapacity $capacity): string {
		if ($capacity === null) {
			return 'another run is sending queued messages right now';
		}
		return match ($capacity->limitedBy) {
			QueueCapacity::LIMIT_HOURLY => 'the limit of ' . $this->configService->getMaxPerHour()
				. ' extractions per hour has been reached; they continue as the hour rolls on',
			QueueCapacity::LIMIT_NO_PROVIDER => 'no AI provider is available for text processing; they will be sent once one is configured',
			default => 'at most ' . $this->configService->getMaxInFlight()
				. ' extraction(s) wait on the model at a time; they go as earlier ones finish',
		};
	}

	/** Short human-readable identification of a message for the activity log. */
	private function describe(ImapMessage|ImapEnvelope $message): string {
		$subject = $message->subject === '' ? '(no subject)' : $message->subject;
		return '"' . $subject . '" ' . $message->messageId;
	}

	/** As describe(), for a message already in the database. */
	private function describeRecord(ProcessedMessage $record): string {
		return '"' . ($record->getSubject() ?? '(no subject)') . '" ' . $record->getMessageId();
	}
}
