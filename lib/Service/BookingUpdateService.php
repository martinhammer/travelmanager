<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdate;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\ColumnText;
use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Exception\UpdateRefusedException;
use OCA\TravelManager\Service\Dto\AppliedUpdate;
use OCA\TravelManager\Service\Dto\BookingState;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\ProposedUpdates;
use OCA\TravelManager\Service\Dto\UpdateChange;
use OCA\TravelManager\Service\Dto\UpdatePlan;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * What later emails say about a booking: proposed here, and made or taken back
 * only when the user says so. {@see UpdatePlanner} decides what changes; this
 * keeps the rows and the booking in step.
 *
 * Every write locks the booking first, so that two tabs, or a tab and the
 * background job, take turns. It ends with refresh(), because what one update
 * still has to say depends on the others. Reading writes nothing.
 *
 * @psalm-import-type TravelManagerBookingUpdate from \OCA\TravelManager\ResponseDefinitions
 */
class BookingUpdateService {
	private const DATE_FORMAT = 'Y-m-d\TH:i:s';
	private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	public function __construct(
		private BookingMapper $bookingMapper,
		private BookingUpdateMapper $updateMapper,
		private ProcessedMessageMapper $messageMapper,
		private UpdatePlanner $planner,
		private ExtractionService $extractionService,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
	}

	/* ------------------------------------------- within the caller's transaction */

	/**
	 * Forget what this email proposed before, except what the user applied. This is
	 * what makes a retry replace a proposal, and ask again about a rejected one.
	 */
	public function withdraw(string $userId, string $messageId): void {
		$this->updateMapper->deleteUnappliedOfMessage($userId, $messageId);
	}

	/**
	 * Store what one email says about bookings the user has, where it is news.
	 *
	 * @param array<int, non-empty-list<ExtractedUpdate>> $said per booking id
	 */
	public function propose(string $userId, string $messageId, array $said): ProposedUpdates {
		if ($said === []) {
			return new ProposedUpdates();
		}
		// Always in the same order, so that two emails about the same two bookings
		// cannot each hold the one the other waits for.
		ksort($said);
		$now = $this->timeFactory->getDateTime();
		$sentAt = $this->sentAt($userId, $messageId) ?? $now;
		$count = 0;
		$notes = [];
		$missedChange = false;
		foreach ($said as $bookingId => $entries) {
			try {
				$booking = $this->lock($userId, $bookingId);
			} catch (DoesNotExistException) {
				continue; // Deleted since it was matched.
			}
			$extracted = json_encode($entries, self::JSON_FLAGS);
			// Planned from what is stored, as every later plan is.
			$plan = $this->planner->plan(
				self::state($booking),
				self::entries($extracted),
				$sentAt->format(self::DATE_FORMAT),
				$this->ages($booking, $this->updateMapper->findForBooking($userId, $bookingId)),
			);
			$notes = [...$notes, ...$plan->notes];
			if ($plan->reason === UpdatePlan::REASON_NOTHING_NEW) {
				if ($plan->legsNotPlaced || array_filter($entries, static fn (ExtractedUpdate $entry): bool => $entry->status === 'changed') !== []) {
					$notes[] = 'This email reports a change to booking #' . (string)$bookingId . ' that the app could not find.';
					$missedChange = true;
				}
				continue;
			}
			$update = new BookingUpdate();
			$update->setUserId($userId);
			$update->setBookingId($bookingId);
			$update->setSourceMessageId($messageId);
			$update->setSentAt($sentAt);
			$update->setExtracted($extracted);
			$update->setState(BookingUpdate::STATE_PENDING);
			$update->setCreatedAt($now);
			$this->updateMapper->insert($update);
			$this->refresh($userId, $bookingId);
			$count++;
		}
		return new ProposedUpdates($count, array_values(array_unique($notes)), $missedChange);
	}

	/**
	 * Settle again which undecided updates still have something to say. What the
	 * user rejected stays rejected.
	 */
	public function refresh(string $userId, int $bookingId): void {
		$updates = $this->updateMapper->findForBooking($userId, $bookingId);
		$open = array_filter($updates, self::isOpen(...));
		if ($open === []) {
			return;
		}
		$booking = $this->bookingMapper->find($bookingId, $userId);
		$state = self::state($booking);
		$ages = $this->ages($booking, $updates);
		foreach ($open as $update) {
			$reason = $this->planFor($update, $state, $ages)->reason;
			$target = $reason === null ? BookingUpdate::STATE_PENDING : BookingUpdate::STATE_REJECTED;
			if ($update->getState() === $target && $update->getReason() === $reason) {
				continue;
			}
			$this->updateMapper->decide($update, $target, $reason, null, $reason === null ? null : $this->timeFactory->getDateTime());
		}
	}

	/** Make every other write to this booking wait, and read it as it then is. */
	public function lock(string $userId, int $bookingId): Booking {
		$this->bookingMapper->lock($userId, $bookingId);
		return $this->bookingMapper->find($bookingId, $userId);
	}

	/* ---------------------------------------------------------- what the user does */

	/**
	 * Make the changes the user was shown.
	 *
	 * @param string $token the plan's, as it was shown
	 * @throws DoesNotExistException when the update is not the user's
	 * @throws UpdateRefusedException
	 */
	public function apply(string $userId, int $updateId, string $token): Booking {
		return $this->decide($userId, $updateId, function (Booking $booking, BookingUpdate $update, array $all) use ($token): void {
			$this->requireState($update, BookingUpdate::STATE_PENDING);
			$state = self::state($booking);
			$plan = $this->planFor($update, $state, $this->ages($booking, $all));
			if ($plan->changes === [] || !hash_equals($plan->token, $token)) {
				throw new UpdateRefusedException('This update is no longer what you were shown. Check it again before you apply it.');
			}
			$this->write($booking, $this->planner->apply($state, $plan));

			// Undo goes by this order, and the column holds whole seconds.
			$decidedAt = $this->timeFactory->getDateTime();
			$applied = self::applied($all);
			$lastAt = array_pop($applied)?->getDecidedAt();
			if ($lastAt !== null && $lastAt->getTimestamp() >= $decidedAt->getTimestamp()) {
				$decidedAt = (clone $lastAt)->modify('+1 second');
			}
			$this->settle($update, BookingUpdate::STATE_APPLIED, json_encode($plan->changes, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION), $decidedAt);
		});
	}

	/**
	 * @throws DoesNotExistException when the update is not the user's
	 * @throws UpdateRefusedException
	 */
	public function reject(string $userId, int $updateId): Booking {
		return $this->decide($userId, $updateId, function (Booking $booking, BookingUpdate $update): void {
			$this->requireState($update, BookingUpdate::STATE_PENDING);
			$this->settle($update, BookingUpdate::STATE_REJECTED, null, $this->timeFactory->getDateTime());
		});
	}

	/**
	 * Take a rejection back. Whether the update then waits again or has nothing left
	 * to say is for refresh() to find out.
	 *
	 * @throws DoesNotExistException when the update is not the user's
	 * @throws UpdateRefusedException
	 */
	public function reopen(string $userId, int $updateId): Booking {
		return $this->decide($userId, $updateId, function (Booking $booking, BookingUpdate $update): void {
			$this->requireState($update, BookingUpdate::STATE_REJECTED);
			if ($update->getReason() !== null) {
				throw new UpdateRefusedException('This update has nothing left to change on the booking.');
			}
			$this->settle($update, BookingUpdate::STATE_PENDING, null, null);
		});
	}

	/**
	 * Take back every rejection the user made of what one email proposed. One on a
	 * booking that is put away stays as it is.
	 *
	 * @return bool false when there were such updates and none of them waits again,
	 *              because the bookings have come to say the same
	 */
	public function reopenAllFrom(string $userId, string $messageId): bool {
		$hadAny = false;
		$waits = false;
		foreach ($this->updateMapper->findBookingIdsOfMessage($userId, $messageId) as $bookingId) {
			foreach ($this->updateMapper->findForBooking($userId, $bookingId) as $update) {
				if ($update->getSourceMessageId() !== $messageId
					|| $update->getState() !== BookingUpdate::STATE_REJECTED || $update->getReason() !== null) {
					continue;
				}
				$hadAny = true;
				try {
					$this->reopen($userId, $update->getId());
					$waits = $waits || $this->updateMapper->find($update->getId(), $userId)->getState() === BookingUpdate::STATE_PENDING;
				} catch (DoesNotExistException|UpdateRefusedException) {
					continue; // Gone, put away or decided again since it was read.
				}
			}
		}
		return $waits || !$hadAny;
	}

	/**
	 * Put back what the booking's latest applied update changed. The update waits
	 * for a decision again.
	 *
	 * @throws DoesNotExistException when the update is not the user's
	 * @throws UpdateRefusedException
	 */
	public function undo(string $userId, int $updateId): Booking {
		return $this->decide($userId, $updateId, function (Booking $booking, BookingUpdate $update, array $all): void {
			$this->requireState($update, BookingUpdate::STATE_APPLIED);
			$applied = self::applied($all);
			if (array_pop($applied)?->getId() !== $update->getId()) {
				throw new UpdateRefusedException('Only the latest update applied to a booking can be undone. Undo the newer one first.');
			}
			$before = $this->before($update, self::state($booking));
			if ($before === null) {
				throw new UpdateRefusedException('The booking has changed since this update was applied, so it cannot be undone.');
			}
			$this->write($booking, $before);
			$this->settle($update, BookingUpdate::STATE_PENDING, null, null);
		});
	}

	/**
	 * @param \Closure(Booking, BookingUpdate, list<BookingUpdate>): void $work
	 */
	private function decide(string $userId, int $updateId, \Closure $work): Booking {
		// Only to know which booking to lock; what it says is read again after that.
		$bookingId = $this->updateMapper->find($updateId, $userId)->getBookingId();
		$this->db->beginTransaction();
		try {
			$booking = $this->lock($userId, $bookingId);
			if (!self::isLive($booking)) {
				throw new UpdateRefusedException('This booking is ' . $booking->getReviewState() . '. Restore it first.');
			}
			$all = $this->updateMapper->findForBooking($userId, $bookingId);
			$update = array_values(array_filter($all, static fn (BookingUpdate $row): bool => $row->getId() === $updateId))[0]
				?? throw new DoesNotExistException('Update ' . (string)$updateId . ' is gone');
			$work($booking, $update, $all);
			$this->refresh($userId, $bookingId);
			$booking = $this->bookingMapper->find($bookingId, $userId);
			$this->db->commit();
			return $booking;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function requireState(BookingUpdate $update, string $state): void {
		if ($update->getState() !== $state) {
			throw new UpdateRefusedException(self::alreadyDecided());
		}
	}

	private function settle(BookingUpdate $update, string $state, ?string $changes, ?\DateTime $decidedAt): void {
		if (!$this->updateMapper->decide($update, $state, null, $changes, $decidedAt)) {
			throw new UpdateRefusedException(self::alreadyDecided());
		}
	}

	private static function alreadyDecided(): string {
		return 'This update was changed in the meantime. Reload the booking to see it as it is now.';
	}

	/* ------------------------------------------------------------- what is shown */

	/**
	 * A booking's updates: those to decide on, oldest first, then the decided ones,
	 * newest first. On a booking that is put away there is nothing to decide.
	 *
	 * @return list<TravelManagerBookingUpdate>
	 */
	public function updatesOf(Booking $booking): array {
		$userId = $booking->getUserId();
		$all = $this->updateMapper->findForBooking($userId, $booking->getId());
		if ($all === []) {
			return [];
		}
		$isLive = self::isLive($booking);
		$state = self::state($booking);
		$ages = $this->ages($booking, $all);
		$applied = self::applied($all);
		$latest = array_pop($applied)?->getId();
		$messages = $this->messageMapper->findSubjects($userId, array_values(array_unique(
			array_map(static fn (BookingUpdate $update): string => $update->getSourceMessageId(), $all),
		)));
		$pending = [];
		$decided = [];
		foreach ($all as $update) {
			$isPending = $update->getState() === BookingUpdate::STATE_PENDING;
			$plan = $isPending && $isLive ? $this->planFor($update, $state, $ages) : null;
			// An upgrade can leave a pending row with nothing in it; the next write
			// to the booking settles it.
			if ($isPending && ($plan === null || $plan->changes === [])) {
				continue;
			}
			$row = [
				'id' => $update->getId(),
				'bookingId' => $update->getBookingId(),
				'state' => $update->getState(),
				'reason' => $update->getReason(),
				'sentAt' => $update->getSentAt()?->format(\DateTimeInterface::ATOM),
				'decidedAt' => $update->getDecidedAt()?->format(\DateTimeInterface::ATOM),
				'message' => $messages[$update->getSourceMessageId()] ?? null,
				'canUndo' => $isLive && $update->getId() === $latest && $this->before($update, $state) !== null,
				'plan' => $plan === null ? null : [
					'changes' => self::shown($plan->changes),
					'replaced' => self::shown($plan->replaced),
					'token' => $plan->token,
				],
			];
			if ($isPending) {
				$pending[] = $row;
			} else {
				$decided[] = $row;
			}
		}
		return [...$pending, ...array_reverse($decided)];
	}

	/**
	 * What became of everything one email said, without the plans: those are shown
	 * on the booking.
	 *
	 * @return list<TravelManagerBookingUpdate>
	 */
	public function updatesFrom(ProcessedMessage $message): array {
		$userId = $message->getUserId();
		$rows = [];
		foreach ($this->updateMapper->findBookingIdsOfMessage($userId, $message->getMessageId()) as $bookingId) {
			try {
				$booking = $this->bookingMapper->find($bookingId, $userId);
			} catch (DoesNotExistException) {
				continue;
			}
			foreach ($this->updatesOf($booking) as $row) {
				if (($row['message']['id'] ?? null) === $message->getId()) {
					$row['plan'] = null;
					$rows[] = $row;
				}
			}
		}
		return $rows;
	}

	/**
	 * @param list<UpdateChange> $changes
	 * @return list<array{kind: string, path: string, before: mixed, after: mixed, replacedAt?: string}>
	 */
	private static function shown(array $changes): array {
		$rows = [];
		foreach ($changes as $change) {
			if ($change->kind === UpdateChange::ORDER_LEGS) {
				continue; // Comes with a change that is shown.
			}
			$row = $change->jsonSerialize();
			if (isset($row['replacedAt'])) {
				// With its zone, as every other time in the response.
				$row['replacedAt'] = (new \DateTimeImmutable($row['replacedAt'], new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/* ------------------------------------------------------------------- helpers */

	private static function isLive(Booking $booking): bool {
		return in_array($booking->getReviewState(), [Booking::REVIEW_DRAFT, Booking::REVIEW_CONFIRMED], true);
	}

	/** The booking as it was before an applied update, or null when that cannot be had back. */
	private function before(BookingUpdate $update, BookingState $state): ?BookingState {
		$changes = self::changes($update);
		return $changes === null ? null : $this->planner->undo($state, $changes);
	}

	/** The booking's own facts only: what the user decided about it is left alone. */
	private function write(Booking $booking, BookingState $state): void {
		$booking->setStatus($state->status);
		$booking->setProvider($state->provider);
		$booking->setBookingReference($state->bookingReference);
		$booking->setConfirmationNumber($state->confirmationNumber);
		$booking->setDetails(json_encode($state->details, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION));
		[$start, $end] = $this->extractionService->span($state->type, $state->details);
		if ($start !== null) {
			$booking->setStartDate(new \DateTime($start));
			$booking->setEndDate($end === null ? null : new \DateTime($end));
		}
		$booking->setUpdatedAt($this->timeFactory->getDateTime());
		$this->bookingMapper->update($booking);
	}

	private function planFor(BookingUpdate $update, BookingState $state, FieldAges $ages): UpdatePlan {
		return $this->planner->plan($state, self::entries($update->getExtracted()), $update->getSentAt()?->format(self::DATE_FORMAT), $ages);
	}

	/**
	 * @param list<BookingUpdate> $updates all of the booking's
	 */
	private function ages(Booking $booking, array $updates): FieldAges {
		$sourceId = $booking->getSourceMessageId();
		$applied = [];
		foreach (self::applied($updates) as $update) {
			$sentAt = $update->getSentAt();
			if ($sentAt !== null) {
				$applied[] = new AppliedUpdate($sentAt->format(self::DATE_FORMAT), self::changes($update) ?? []);
			}
		}
		return new FieldAges(
			$sourceId === null ? null : $this->sentAt($booking->getUserId(), $sourceId)?->format(self::DATE_FORMAT),
			$applied,
		);
	}

	/**
	 * When an email was written, or null when that is not known. Without its text, as
	 * in a backup that leaves it out, it may have been a forwarded one: then the date
	 * it arrived would make everything said since look older than the booking.
	 */
	private function sentAt(string $userId, string $messageId): ?\DateTime {
		$message = $this->messageMapper->findByMessageId($userId, $messageId);
		$text = $message?->getBodyText();
		if ($message === null || $text === null) {
			return null;
		}
		$sentAt = ForwardedMail::sentAt($message->getSentAt(), $message->getSubject(), $text);
		return $sentAt === null ? null : \DateTime::createFromImmutable($sentAt);
	}

	/**
	 * @param list<BookingUpdate> $updates
	 * @return list<BookingUpdate> in the order they were applied
	 */
	private static function applied(array $updates): array {
		$applied = array_values(array_filter($updates, static fn (BookingUpdate $update): bool => $update->getState() === BookingUpdate::STATE_APPLIED));
		usort($applied, static fn (BookingUpdate $a, BookingUpdate $b): int => [$a->getDecidedAt()?->getTimestamp() ?? 0, $a->getId()]
			<=> [$b->getDecidedAt()?->getTimestamp() ?? 0, $b->getId()]);
		return $applied;
	}

	/** Whether the user has not decided it: it waits, or it closed itself. */
	private static function isOpen(BookingUpdate $update): bool {
		return $update->getState() === BookingUpdate::STATE_PENDING
			|| ($update->getState() === BookingUpdate::STATE_REJECTED && $update->getReason() !== null);
	}

	private static function state(Booking $booking): BookingState {
		return new BookingState(
			$booking->getType(),
			$booking->getStatus(),
			$booking->getProvider(),
			$booking->getBookingReference(),
			$booking->getConfirmationNumber(),
			$booking->decodedDetails(),
		);
	}

	/**
	 * @return list<ExtractedUpdate>
	 */
	private static function entries(string $json): array {
		$entries = [];
		foreach (self::records($json) as $entry) {
			$read = ExtractedUpdate::fromJson($entry);
			// Cut here as in the column, so that undo finds what was written.
			$entries[] = new ExtractedUpdate(
				$read->status,
				ColumnText::fit($read->provider),
				ColumnText::fit($read->bookingReference),
				ColumnText::fit($read->confirmationNumber),
				$read->details,
			);
		}
		return $entries;
	}

	/**
	 * @return list<UpdateChange>|null null when one of them cannot be read: part of
	 *                                 a set of changes cannot be taken back
	 */
	private static function changes(BookingUpdate $update): ?array {
		$changes = [];
		foreach (self::records($update->getChanges() ?? '') as $record) {
			$change = UpdateChange::fromJson($record);
			if ($change === null) {
				return null;
			}
			$changes[] = $change;
		}
		return $changes === [] ? null : $changes;
	}

	/**
	 * @return list<array<array-key, mixed>>
	 */
	private static function records(string $json): array {
		/** @var mixed $list */
		$list = json_decode($json, true);
		return is_array($list) ? array_values(array_filter($list, static fn (mixed $value): bool => is_array($value))) : [];
	}
}
