<?php

declare(strict_types=1);

namespace OCA\TravelManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<BookingUpdate>
 */
class BookingUpdateMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'travelmanager_updates', BookingUpdate::class);
	}

	/**
	 * @throws DoesNotExistException when the user has no such update
	 */
	public function find(int $id, string $userId): BookingUpdate {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * Everything later emails said about one booking, decided or not.
	 *
	 * @return list<BookingUpdate> by when the emails were sent
	 */
	public function findForBooking(string $userId, int $bookingId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('booking_id', $qb->createNamedParameter($bookingId, IQueryBuilder::PARAM_INT)))
			->orderBy('sent_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * The bookings one email has updates for, applied and rejected ones included.
	 *
	 * @return list<int>
	 */
	public function findBookingIdsOfMessage(string $userId, string $messageId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('booking_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('source_message_id', $qb->createNamedParameter($messageId)))
			->orderBy('booking_id', 'ASC');
		$result = $qb->executeQuery();
		/** @var list<array{booking_id: string|int}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): int => (int)$row['booking_id'], $rows);
	}

	/**
	 * Move an update to another state, **only if it is still in the one it was read
	 * in**, as requeueForRetry() does for a message.
	 *
	 * @return bool false when someone else was first
	 */
	public function decide(BookingUpdate $read, string $state, ?string $reason, ?string $changes, ?\DateTime $decidedAt): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter($state))
			->set('reason', $qb->createNamedParameter($reason))
			->set('changes', $qb->createNamedParameter($changes))
			->set('decided_at', $qb->createNamedParameter($decidedAt, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($read->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($read->getUserId())))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($read->getState())));
		return $qb->executeStatement() === 1;
	}

	/** What an email proposed and the user has not applied. */
	public function deleteUnappliedOfMessage(string $userId, string $messageId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('source_message_id', $qb->createNamedParameter($messageId)))
			->andWhere($qb->expr()->neq('state', $qb->createNamedParameter(BookingUpdate::STATE_APPLIED)));
		$qb->executeStatement();
	}

	/**
	 * Every update of a user's bookings, for a backup.
	 *
	 * @return BookingUpdate[]
	 */
	public function findAllOldestFirst(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function countForUser(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** For a booking that is deleted for good, in the same transaction. */
	public function deleteForBooking(string $userId, int $bookingId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('booking_id', $qb->createNamedParameter($bookingId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Goes with BookingMapper::deleteAllForUser: an update means nothing without its booking. */
	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}
}
