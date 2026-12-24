<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/** What one mailbox read should do. */
class ReadPlan {
	/** Read from the first message, with a new cursor. */
	public const START = 'start';
	/** Read what is above the cursor. */
	public const READ = 'read';
	/** Nothing has arrived since the last read. */
	public const UP_TO_DATE = 'up_to_date';

	public const REASON_FIRST_READ = 'first_read';
	public const REASON_MAILBOX_CHANGED = 'mailbox_changed';
	public const REASON_UIDVALIDITY_CHANGED = 'uidvalidity_changed';

	public function __construct(
		/** @var self::START|self::READ|self::UP_TO_DATE */
		public readonly string $action,
		public readonly CursorState $state,
		/** @var self::REASON_*|null why it starts over; null otherwise */
		public readonly ?string $reason = null,
	) {
	}
}
