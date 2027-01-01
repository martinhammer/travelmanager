<?php

declare(strict_types=1);

namespace OCA\TravelManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * What one later email says about one booking, and what became of it.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getBookingId()
 * @method void setBookingId(int $bookingId)
 * @method string getSourceMessageId()
 * @method void setSourceMessageId(string $sourceMessageId)
 * @method \DateTime|null getSentAt()
 * @method void setSentAt(\DateTime $sentAt)
 * @method string getExtracted()
 * @method void setExtracted(string $extracted)
 * @method string getState()
 * @method void setState(string $state)
 * @method string|null getReason()
 * @method void setReason(?string $reason)
 * @method string|null getChanges()
 * @method void setChanges(?string $changes)
 * @method \DateTime|null getCreatedAt()
 * @method void setCreatedAt(?\DateTime $createdAt)
 * @method \DateTime|null getDecidedAt()
 * @method void setDecidedAt(?\DateTime $decidedAt)
 *
 * @psalm-suppress PropertyNotSetInConstructor
 */
class BookingUpdate extends Entity {
	public const STATE_PENDING = 'pending';
	public const STATE_APPLIED = 'applied';
	public const STATE_REJECTED = 'rejected';

	protected string $userId = '';
	protected int $bookingId = 0;
	/** The RFC Message-ID of the email. */
	protected string $sourceMessageId = '';
	/** When the email was sent, or when the row was made if the email does not say. Never null once stored. */
	protected ?\DateTime $sentAt = null;
	/** JSON list of what the email said about this booking, one entry per ExtractedUpdate. */
	protected string $extracted = '';
	/** `pending`, `applied` or `rejected`. */
	protected string $state = self::STATE_PENDING;
	/**
	 * Why a rejected row closed itself: `replaced` or `nothing_new`. Null on one the
	 * user rejected, which is how the two are told apart.
	 */
	protected ?string $reason = null;
	/** JSON list of UpdateChange, written when the update is applied: what Undo restores. */
	protected ?string $changes = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $decidedAt = null;

	public function __construct() {
		$this->addType('bookingId', 'integer');
		$this->addType('sentAt', 'datetime');
		$this->addType('createdAt', 'datetime');
		$this->addType('decidedAt', 'datetime');
	}
}
