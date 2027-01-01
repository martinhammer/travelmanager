<?php

declare(strict_types=1);

namespace OCA\TravelManager\Db;

use OCA\TravelManager\Service\Dto\MessageListQuery;
use OCA\TravelManager\Service\Dto\MessageSummary;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<ProcessedMessage>
 */
class ProcessedMessageMapper extends QBMapper {
	/**
	 * What a list reads: every column except `body_text` and `last_response`, each
	 * up to 20 000 characters that would pass through PHP even if never sent.
	 */
	private const LIST_COLUMNS = [
		'id', 'user_id', 'mailbox', 'message_id', 'status', 'subject', 'sender', 'sent_at', 'attempts',
		'failure_kind', 'issue_reasons', 'related_booking_ids', 'error', 'processed_at', 'discarded', 'attachments',
	];

	/** The statuses each list filter holds; `all` and `discarded` are not about status. */
	private const FILTER_STATUSES = [
		'waiting' => [ProcessedMessage::STATUS_QUEUED, ProcessedMessage::STATUS_PROCESSING],
		'attention' => [ProcessedMessage::STATUS_FAILED, ProcessedMessage::STATUS_DROPPED],
		'bookings' => [ProcessedMessage::STATUS_PROCESSED, ProcessedMessage::STATUS_RELATED],
		'no_booking' => [ProcessedMessage::STATUS_NO_BOOKING],
	];

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'travelmanager_messages', ProcessedMessage::class);
	}

	/**
	 * Dedup check (V6): which of these RFC Message-IDs does this user's ledger have?
	 *
	 * @param list<string> $messageIds
	 * @return list<string>
	 */
	public function findKnownMessageIds(string $userId, array $messageIds): array {
		$known = [];
		// Sliced because databases limit how many values one IN may hold.
		foreach (array_chunk($messageIds, 500) as $slice) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('message_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('message_id', $qb->createNamedParameter($slice, IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			/** @var list<array{message_id: string}> $rows */
			$rows = $result->fetchAll();
			$result->closeCursor();
			foreach ($rows as $row) {
				$known[] = $row['message_id'];
			}
		}
		return $known;
	}

	/**
	 * Forget every processed-message record for a user so the same mailbox
	 * messages will be reprocessed on the next run (developer wipe).
	 */
	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	public function find(int $id, string $userId): ProcessedMessage {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * One page of the Messages list.
	 *
	 * @return list<MessageSummary>
	 */
	public function findPage(string $userId, MessageListQuery $query): array {
		$qb = $this->summaryQuery($userId);
		$this->applyFilter($qb, $userId, $query->filter);
		$this->applyOrder($qb, $query);
		$qb->setFirstResult($query->offset)
			->setMaxResults($query->limit);
		return $this->fetchSummaries($userId, $qb);
	}

	/** How many messages match a list filter, on every page together. */
	public function countMatching(string $userId, string $filter): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$this->applyFilter($qb, $userId, $filter);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function findSummaryByMessageId(string $userId, string $messageId): ?MessageSummary {
		$qb = $this->summaryQuery($userId);
		$qb->andWhere($qb->expr()->eq('message_id', $qb->createNamedParameter($messageId)));
		return $this->fetchSummaries($userId, $qb)[0] ?? null;
	}

	/** Every list column, and two flags in place of the two bulky ones. */
	private function summaryQuery(string $userId): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->select(...self::LIST_COLUMNS)
			->selectAlias(
				// Both halves of ProcessedMessage::canRetry().
				$qb->createFunction('CASE WHEN ' . $qb->expr()->isNotNull('body_text')
					. ' AND ' . $qb->expr()->nonEmptyString('body_text') . ' THEN 1 ELSE 0 END'),
				'can_retry',
			)
			->selectAlias(
				$qb->createFunction('CASE WHEN ' . $qb->expr()->isNotNull('last_response') . ' THEN 1 ELSE 0 END'),
				'has_response',
			)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $qb;
	}

	/**
	 * @return list<MessageSummary>
	 */
	private function fetchSummaries(string $userId, IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|bool|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$updates = $this->findUpdateFacts($userId, array_map(static fn (array $row): string => (string)$row['message_id'], $rows));
		$summaries = [];
		foreach ($rows as $row) {
			$canRetry = (int)$row['can_retry'] === 1;
			$hasResponse = (int)$row['has_response'] === 1;
			// Not columns of the entity, which refuses any it does not declare.
			unset($row['can_retry'], $row['has_response']);
			$message = $this->mapRowToEntity($row);
			$facts = $updates[$message->getMessageId()] ?? null;
			$summaries[] = new MessageSummary(
				$message,
				$canRetry,
				$hasResponse,
				$message->getStatus() === ProcessedMessage::STATUS_RELATED ? $facts['state'] ?? null : null,
				$message->getDiscarded() || ($facts['restorable'] ?? false),
			);
		}
		return $summaries;
	}

	/**
	 * What became of the updates these emails proposed.
	 *
	 * `state` is what the email still has: pending, else applied, else rejected.
	 * One that waits on a booking the user put away is nothing to act on, but it
	 * does wait, so the email does not count as rejected either: null.
	 * `restorable` is whether the user rejected one that can be taken up again.
	 *
	 * @param list<string> $messageIds of one page
	 * @return array<string, array{state: string|null, restorable: bool}>
	 */
	private function findUpdateFacts(string $userId, array $messageIds): array {
		if ($messageIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('u.source_message_id', 'u.state', 'u.reason', 'b.review_state')
			->from('travelmanager_updates', 'u')
			->innerJoin('u', 'travelmanager_bookings', 'b', $qb->expr()->andX(
				$qb->expr()->eq('b.id', 'u.booking_id'),
				$qb->expr()->eq('b.user_id', 'u.user_id'),
			))
			->where($qb->expr()->eq('u.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('u.source_message_id', $qb->createNamedParameter($messageIds, IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		/** @var list<array{source_message_id: string, state: string, reason: ?string, review_state: string}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$found = [];
		foreach ($rows as $row) {
			$isLive = in_array($row['review_state'], [Booking::REVIEW_DRAFT, Booking::REVIEW_CONFIRMED], true);
			$isPending = $row['state'] === BookingUpdate::STATE_PENDING;
			$found[$row['source_message_id']][] = [
				'state' => $isPending && !$isLive ? 'waiting_unseen' : $row['state'],
				'restorable' => $isLive && $row['state'] === BookingUpdate::STATE_REJECTED && $row['reason'] === null,
			];
		}
		$facts = [];
		foreach ($found as $messageId => $updates) {
			$states = array_column($updates, 'state');
			$facts[$messageId] = [
				'state' => match (true) {
					in_array(BookingUpdate::STATE_PENDING, $states, true) => BookingUpdate::STATE_PENDING,
					in_array(BookingUpdate::STATE_APPLIED, $states, true) => BookingUpdate::STATE_APPLIED,
					in_array('waiting_unseen', $states, true) => null,
					default => BookingUpdate::STATE_REJECTED,
				},
				'restorable' => in_array(true, array_column($updates, 'restorable'), true),
			];
		}
		return $facts;
	}

	/**
	 * Which email each of these Message-IDs is, as far as the ledger has them.
	 *
	 * @param list<string> $messageIds
	 * @return array<string, array{id: int, subject: string|null}>
	 */
	public function findSubjects(string $userId, array $messageIds): array {
		$subjects = [];
		foreach (array_chunk($messageIds, 500) as $slice) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'message_id', 'subject')
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->in('message_id', $qb->createNamedParameter($slice, IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			/** @var list<array{id: string|int, message_id: string, subject: ?string}> $rows */
			$rows = $result->fetchAll();
			$result->closeCursor();
			foreach ($rows as $row) {
				$subjects[$row['message_id']] = ['id' => (int)$row['id'], 'subject' => $row['subject']];
			}
		}
		return $subjects;
	}

	private function applyFilter(IQueryBuilder $qb, string $userId, string $filter): void {
		if ($filter === 'all') {
			return;
		}
		if ($filter === 'discarded') {
			// A row on its way to the model again counts as waiting, whatever was
			// decided about its last attempt, so that no row is in two filters.
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->eq('discarded', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
				$qb->expr()->eq('status', $qb->createNamedParameter(ProcessedMessage::STATUS_UNMATCHED)),
				$this->isRejected($qb, $userId),
			))
				->andWhere($qb->expr()->notIn('status', $qb->createNamedParameter(
					self::FILTER_STATUSES['waiting'],
					IQueryBuilder::PARAM_STR_ARRAY,
				)));
			return;
		}
		$qb->andWhere($qb->expr()->in('status', $qb->createNamedParameter(
			self::FILTER_STATUSES[$filter] ?? [],
			IQueryBuilder::PARAM_STR_ARRAY,
		)));
		if ($filter !== 'waiting') {
			$qb->andWhere($qb->expr()->eq('discarded', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
		}
		if ($filter === 'bookings') {
			$qb->andWhere('NOT ' . $this->isRejected($qb, $userId));
		}
	}

	/**
	 * Whether an email is about bookings the user has and nothing came of it: every
	 * update it proposed was rejected. Derived rather than written to `discarded`, so
	 * that taking a rejection back needs no second write. An email that also created a
	 * booking is not `related`, and stays.
	 */
	private function isRejected(IQueryBuilder $qb, string $userId): string {
		$withUpdate = function (string $comparison) use ($qb, $userId): string {
			$update = $this->db->getQueryBuilder();
			$update->select('u.source_message_id')
				->from('travelmanager_updates', 'u')
				// Named on the outer query, which is the one that runs.
				->where($update->expr()->eq('u.user_id', $qb->createNamedParameter($userId)))
				->andWhere($update->getColumnName('u.state') . $comparison . '\'' . BookingUpdate::STATE_REJECTED . '\'');
			return '(' . $update->getSQL() . ')';
		};
		$messageId = $qb->getColumnName('message_id');
		return '(' . $qb->getColumnName('status') . ' = \'' . ProcessedMessage::STATUS_RELATED . '\''
			. ' AND ' . $messageId . ' IN ' . $withUpdate(' = ')
			. ' AND ' . $messageId . ' NOT IN ' . $withUpdate(' <> ') . ')';
	}

	private function applyOrder(IQueryBuilder $qb, MessageListQuery $query): void {
		$direction = $query->direction === 'asc' ? 'ASC' : 'DESC';
		switch ($query->sort) {
			case 'received':
				// When it arrived in the mailbox, where known: the order it was
				// read in says little once a backlog is read in one run.
				$this->orderNullsLast($qb, 'sent_at', $direction);
				$this->orderNullsLast($qb, 'processed_at', $direction);
				break;
			case 'processed':
				$this->orderNullsLast($qb, 'processed_at', $direction);
				break;
			case 'attempts':
				$qb->addOrderBy('attempts', $direction);
				break;
			case 'subject':
			case 'sender':
				$text = 'NULLIF(' . $qb->getColumnName($query->sort) . ', \'\')';
				$qb->addOrderBy($qb->createFunction('CASE WHEN ' . $text . ' IS NULL THEN 1 ELSE 0 END'), 'ASC')
					->addOrderBy($qb->createFunction('LOWER(' . $text . ')'), $direction);
				break;
			case 'status':
				$case = 'CASE ' . $qb->getColumnName('status');
				foreach (ProcessedMessage::STATUS_ORDER as $rank => $status) {
					$case .= ' WHEN \'' . $status . '\' THEN ' . (string)$rank;
				}
				$case .= ' ELSE ' . (string)count(ProcessedMessage::STATUS_ORDER) . ' END';
				$qb->addOrderBy($qb->createFunction($case), $direction);
				break;
		}
		// Rows that compare equal must not swap between two pages.
		$qb->addOrderBy('id', 'ASC');
	}

	/**
	 * Databases disagree on where NULL sorts, so it gets a key of its own.
	 *
	 * @param 'ASC'|'DESC' $direction
	 */
	private function orderNullsLast(IQueryBuilder $qb, string $column, string $direction): void {
		$qb->addOrderBy($qb->createFunction('CASE WHEN ' . $qb->getColumnName($column) . ' IS NULL THEN 1 ELSE 0 END'), 'ASC')
			->addOrderBy($column, $direction);
	}

	/**
	 * The whole ledger, oldest first. Not {@see findPage}: a backup
	 * that stopped at one page would forget the rest of the dedup record.
	 *
	 * @return ProcessedMessage[]
	 */
	public function findAllOldestFirst(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Every RFC Message-ID in a user's ledger, without the bulky columns.
	 *
	 * @return array<string, int> Message-ID => row id
	 */
	public function findIdsByMessageId(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'message_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		/** @var list<array{id: string|int, message_id: string}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$ids = [];
		foreach ($rows as $row) {
			$ids[$row['message_id']] = (int)$row['id'];
		}
		return $ids;
	}

	/**
	 * Rows in a status across **all** users. The extraction limits are
	 * instance-wide, so this is deliberately not partitioned by user — the one
	 * place in this mapper that is not.
	 */
	public function countByStatus(string $status): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function countForUserByStatus(string $userId, string $status): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * The users with at least one row in a status — who has queued work.
	 *
	 * @return list<string>
	 */
	public function findUserIdsWithStatus(string $status): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$result = $qb->executeQuery();
		/** @var list<array{user_id: string|int}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): string => (string)$row['user_id'], $rows);
	}

	/**
	 * A user's row ids in a status, **oldest first by id** — insertion order,
	 * which within one mailbox read is UID order. That is the order the queue
	 * releases them in, and booking deduplication depends on it (CLAUDE.md §7).
	 *
	 * @return list<int>
	 */
	public function findIdsForUserByStatus(string $userId, string $status, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		/** @var list<array{id: string|int}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): int => (int)$row['id'], $rows);
	}

	/**
	 * Move one row from queued to processing, **only if it is still queued**.
	 *
	 * The conditional update is what makes the claim safe when two pumps run at
	 * once (a cron tick and a task-completion listener, say): exactly one of them
	 * sees an affected row, so a message is never sent to the model twice.
	 * `processed_at` becomes the moment it was sent — the "Last processed" column.
	 */
	public function claimQueued(int $id, string $userId, \DateTime $now): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(ProcessedMessage::STATUS_PROCESSING))
			->set('processed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(ProcessedMessage::STATUS_QUEUED)));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Put a row back in the queue for a retry, **only if its status is still the
	 * one the caller read**.
	 *
	 * Two Retry clicks, or a click and a second tab, both read `failed` before
	 * either wrote anything; each then queued its own attempt, and whichever
	 * answer landed last won. One conditional statement lets exactly one of them
	 * through. Everything a retry resets is in the same statement, so a pump
	 * claiming the row a moment later cannot be overwritten by a second write.
	 */
	public function requeueForRetry(int $id, string $userId, string $fromStatus, \DateTime $now): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(ProcessedMessage::STATUS_QUEUED))
			->set('error', $qb->createNamedParameter(null))
			->set('failure_kind', $qb->createNamedParameter(null))
			->set('issue_reasons', $qb->createNamedParameter(null))
			->set('related_booking_ids', $qb->createNamedParameter(null))
			->set('discarded', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->set('processed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($fromStatus)));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Rows in a status across all users, oldest first. For housekeeping over the
	 * in-flight set, which the cap keeps small.
	 *
	 * @return ProcessedMessage[]
	 */
	public function findByStatus(string $status, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByMessageId(string $userId, string $messageId): ?ProcessedMessage {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('message_id', $qb->createNamedParameter($messageId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
