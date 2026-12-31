<?php

declare(strict_types=1);

namespace OCA\TravelManager\Db;

use OCA\TravelManager\Service\Dto\AttachmentRecord;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getMailbox()
 * @method void setMailbox(string $mailbox)
 * @method string getMessageId()
 * @method void setMessageId(string $messageId)
 * @method int|null getUidValidity()
 * @method void setUidValidity(?int $uidValidity)
 * @method int|null getImapUid()
 * @method void setImapUid(?int $imapUid)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getSubject()
 * @method void setSubject(?string $subject)
 * @method string|null getSender()
 * @method void setSender(?string $sender)
 * @method \DateTime|null getSentAt()
 * @method void setSentAt(?\DateTime $sentAt)
 * @method string|null getBodyText()
 * @method void setBodyText(?string $bodyText)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method string|null getFailureKind()
 * @method void setFailureKind(?string $failureKind)
 * @method string|null getIssueReasons()
 * @method void setIssueReasons(?string $issueReasons)
 * @method string|null getRelatedBookingIds()
 * @method void setRelatedBookingIds(?string $relatedBookingIds)
 * @method string|null getError()
 * @method void setError(?string $error)
 * @method string|null getLastResponse()
 * @method void setLastResponse(?string $lastResponse)
 * @method \DateTime|null getProcessedAt()
 * @method void setProcessedAt(?\DateTime $processedAt)
 * @method bool getDiscarded()
 * @method void setDiscarded(bool $discarded)
 * @method string|null getAttachments()
 * @method void setAttachments(?string $attachments)
 *
 * @psalm-import-type TravelManagerMessage from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress PropertyNotSetInConstructor
 */
class ProcessedMessage extends Entity implements \JsonSerializable {
	/**
	 * Read from the mailbox and stored, not yet sent to the model. Reading and
	 * scheduling are separate steps so that how much mail we read never decides
	 * how hard we lean on the provider — ExtractionQueue releases these under the
	 * admin's in-flight cap and hourly budget.
	 */
	public const STATUS_QUEUED = 'queued';
	/** Sent to the model; waiting for Task Processing to report back. */
	public const STATUS_PROCESSING = 'processing';
	public const STATUS_PROCESSED = 'processed';
	public const STATUS_FAILED = 'failed';
	/** The model reported no booking in this email — nothing to retry. */
	public const STATUS_NO_BOOKING = 'no_booking';
	/**
	 * The model *did* report booking(s), but validation refused every one of
	 * them (usually an unparseable anchoring date). Unlike no_booking this is
	 * worth retrying or tuning the prompt against.
	 */
	public const STATUS_DROPPED = 'dropped';
	/**
	 * Every booking in this email matched one the user already has. The MVP
	 * creates a booking from one message only and never updates it from a
	 * later one, so this is reported rather than applied.
	 */
	public const STATUS_RELATED = 'related';
	/**
	 * A cancellation or change of a booking the user does not have. Listed under
	 * Discarded, since there is nothing to decide; a retry turns it into an update
	 * once the email that made the booking has been read.
	 */
	public const STATUS_UNMATCHED = 'unmatched';

	/**
	 * Every status in the order a list sorted by status shows them: what needs
	 * the user, then what is still on its way, then what is settled. The labels
	 * on screen are translated, so the server cannot sort by those.
	 */
	public const STATUS_ORDER = [
		self::STATUS_FAILED,
		self::STATUS_DROPPED,
		self::STATUS_QUEUED,
		self::STATUS_PROCESSING,
		self::STATUS_RELATED,
		self::STATUS_UNMATCHED,
		self::STATUS_NO_BOOKING,
		self::STATUS_PROCESSED,
	];

	/**
	 * Why the last attempt failed. Retrying a provider/transport failure
	 * verbatim usually works; retrying a validation failure is a coin flip, and
	 * the real fix is normally the prompt.
	 */
	public const FAILURE_SCHEDULE = 'schedule';
	public const FAILURE_PROVIDER = 'provider';
	public const FAILURE_VALIDATION = 'validation';
	/**
	 * Nothing readable was found in the email, so it was never sent: asking the
	 * model about an empty body only gets a confident "no booking" back, which
	 * hides the fault. Not retryable — there is no text to retry with.
	 */
	public const FAILURE_NO_TEXT = 'no_text';
	/**
	 * The email itself could not be read from the mailbox, run after run, so it
	 * was recorded by its headers and skipped. Not retryable: there is no text.
	 */
	public const FAILURE_READ = 'read';

	protected string $userId = '';
	protected string $mailbox = '';
	protected string $messageId = '';
	protected ?int $uidValidity = null;
	protected ?int $imapUid = null;
	protected string $status = self::STATUS_PROCESSED;
	protected ?string $subject = null;
	/** Display form of the From header ("KLM <noreply@klm.com>"); null on rows ingested before it was captured. */
	protected ?string $sender = null;
	protected ?\DateTime $sentAt = null;
	/** Plain-text body as fed to the model; retained so extraction can be re-run. */
	protected ?string $bodyText = null;
	protected int $attempts = 0;
	protected ?string $failureKind = null;
	/**
	 * Comma-separated ExtractionIssue::REASON_* slugs from the last attempt. The
	 * branchable form of what `error` says in prose — see Version1700.
	 */
	protected ?string $issueReasons = null;
	/**
	 * Comma-separated ids of the bookings this email matched but did not touch.
	 * The branchable form of what `error` says in prose — see Version1800.
	 */
	protected ?string $relatedBookingIds = null;
	protected ?string $error = null;
	/** Raw model output from the last attempt, truncated — the thing you read to diagnose a failure. */
	protected ?string $lastResponse = null;
	protected ?\DateTime $processedAt = null;
	/**
	 * The user's own decision, and the only column here they write: this row is
	 * not worth keeping open and should stop asking for attention — the same word
	 * a booking uses, meaning the same thing. Orthogonal to `status`, which
	 * stays what the pipeline observed — a discarded row still says *why* nothing
	 * was extracted, which is what prompt tuning reads. Cleared by a retry, since
	 * re-running is how you say you think it can work after all.
	 */
	protected bool $discarded = false;
	/**
	 * JSON list of AttachmentRecord: every PDF attachment found at ingestion and
	 * what became of it. Null when the email had none. Fixed at ingestion, so a
	 * retry leaves it alone — see Version2600.
	 */
	protected ?string $attachments = null;

	public function __construct() {
		$this->addType('uidValidity', 'integer');
		$this->addType('imapUid', 'integer');
		$this->addType('attempts', 'integer');
		$this->addType('sentAt', 'datetime');
		$this->addType('processedAt', 'datetime');
		$this->addType('discarded', 'boolean');
	}

	/** A retry needs the source text; without it the only route back is IMAP. */
	public function canRetry(): bool {
		return $this->bodyText !== null && $this->bodyText !== '';
	}

	/**
	 * @return list<int>
	 */
	public function relatedBookingIdList(): array {
		return $this->relatedBookingIds === null || $this->relatedBookingIds === ''
			? []
			: array_values(array_map('intval', array_filter(explode(',', $this->relatedBookingIds))));
	}

	/**
	 * @return TravelManagerMessage
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'mailbox' => $this->mailbox,
			'messageId' => $this->messageId,
			'subject' => $this->subject,
			'sender' => $this->sender,
			'status' => $this->status,
			'failureKind' => $this->failureKind,
			'issueReasons' => $this->issueReasons === null || $this->issueReasons === ''
				? []
				: array_values(array_filter(explode(',', $this->issueReasons))),
			'relatedBookingIds' => $this->relatedBookingIdList(),
			'error' => $this->error,
			'lastResponse' => $this->lastResponse,
			'attempts' => $this->attempts,
			// The body itself is deliberately not serialised — it is bulky and
			// the list view only needs to know whether a retry is possible.
			'canRetry' => $this->canRetry(),
			'discarded' => $this->discarded,
			'attachments' => AttachmentRecord::decodeList($this->attachments),
			'sentAt' => $this->sentAt?->format(\DateTimeInterface::ATOM),
			'processedAt' => $this->processedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
