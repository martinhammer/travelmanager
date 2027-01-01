<?php

declare(strict_types=1);

namespace OCA\TravelManager\Db;

use OCA\TravelManager\Service\Dto\BookingListQuery;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\TripFacts;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Booking>
 */
class BookingMapper extends QBMapper {
	/** Every column except `details`, which no list shows. */
	private const LIST_COLUMNS = [
		'id', 'user_id', 'trip_id', 'type', 'provider', 'booking_reference', 'confirmation_number',
		'title', 'status', 'review_state', 'source_message_id', 'duplicate_group_id', 'confidence',
		'start_date', 'end_date', 'created_at', 'updated_at', 'confirmed_at',
	];

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'travelmanager_bookings', Booking::class);
	}

	public function find(int $id, string $userId): Booking {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * @return Booking[]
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
	 * @return Booking[]
	 */
	public function findByTrip(string $userId, int $tripId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('trip_id', $qb->createNamedParameter($tripId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * Delete every booking belonging to a user (developer wipe / reprocess).
	 */
	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/**
	 * Hold a booking until the transaction ends. An update that changes nothing does
	 * it on all three databases: `SELECT … FOR UPDATE` does not exist on SQLite. Read
	 * the booking after this, not before.
	 */
	public function lock(string $userId, int $bookingId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_at', 'updated_at')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($bookingId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Put one booking into a group of maybe-duplicates, or take it out (null). */
	public function setDuplicateGroup(string $userId, int $bookingId, ?int $groupId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('duplicate_group_id', $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($bookingId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Up to $limit ids in a duplicate group — enough to tell "alone" from "still
	 * a group" without counting the lot.
	 *
	 * @return list<int>
	 */
	public function duplicateGroupMemberIds(string $userId, int $groupId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('duplicate_group_id', $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		/** @var list<array{id: string|int}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): int => (int)$row['id'], $rows);
	}

	/**
	 * Take one booking out of a group, **only if it is still in that group**.
	 *
	 * The clear that dissolves a group of one names the member it found rather
	 * than the group: a booking that joined in the meantime is in the group too,
	 * and clearing by group would take its flag away with the lone one's.
	 */
	public function clearDuplicateGroupOf(string $userId, int $bookingId, int $groupId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('duplicate_group_id', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookingId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('duplicate_group_id', $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Both identifiers of every booking this user has of one type, as stored.
	 *
	 * Only the two columns: comparing them is the matcher's job, after it has
	 * normalised them (`ES867-772 590` is `es867772590`), and one person's
	 * bookings of one type are a few hundred rows at most. The user/type prefix
	 * of tm_book_user_type_start serves the lookup.
	 *
	 * @return array<int, array{0: ?string, 1: ?string}> id => [reference, confirmation number]
	 */
	public function findIdentifiers(string $userId, string $type): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'booking_reference', 'confirmation_number')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNotNull('booking_reference'),
				$qb->expr()->isNotNull('confirmation_number'),
			));
		$result = $qb->executeQuery();
		/** @var list<array{id: string|int, booking_reference: ?string, confirmation_number: ?string}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$identifiers = [];
		foreach ($rows as $row) {
			$identifiers[(int)$row['id']] = [$row['booking_reference'], $row['confirmation_number']];
		}
		return $identifiers;
	}

	/**
	 * Existing bookings worth comparing an incoming extraction against.
	 *
	 * Deliberately a *candidate* query, not the decision: whether two bookings
	 * are the same one is a judgement about identifiers, operator names and
	 * dates that belongs in BookingMatcher, where it is pure and testable. This
	 * only has to be a superset — cheap, indexed, and generous enough that the
	 * matcher never misses a duplicate because the row was not fetched.
	 *
	 * Two ways in, because either alone would miss real duplicates:
	 * - **the date window**, which catches a second email that labels the
	 *   identifiers differently (or carries none at all);
	 * - **an identifier hit**, which catches a change or rebooking email that
	 *   moved the dates clean out of the window. Those ids come from
	 *   findIdentifiers, compared in PHP, because the columns hold identifiers
	 *   as the model wrote them and SQL cannot strip punctuation portably.
	 *
	 * @param list<int> $ids bookings whose identifiers matched, whatever their dates
	 * @return Booking[]
	 */
	public function findMatchCandidates(
		string $userId,
		string $type,
		?\DateTime $startDate,
		int $windowDays,
		array $ids,
	): array {
		$qb = $this->db->getQueryBuilder();
		$alternatives = [];

		if ($startDate !== null) {
			$from = (clone $startDate)->modify('-' . $windowDays . ' days');
			$to = (clone $startDate)->modify('+' . $windowDays . ' days');
			$alternatives[] = $qb->expr()->andX(
				$qb->expr()->gte('start_date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
				$qb->expr()->lte('start_date', $qb->createNamedParameter($to, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
			);
		}

		if ($ids !== []) {
			$alternatives[] = $qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY));
		}

		if ($alternatives === []) {
			return [];
		}

		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->orX(...$alternatives))
			// Oldest first: the email that created the booking wins ties, which
			// is the same rule one-message-one-booking already follows.
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/* --------------------------------------------------------------- lists */

	/**
	 * One page of a list.
	 *
	 * @return list<BookingSummary>
	 */
	public function findPage(string $userId, BookingListQuery $query): array {
		$qb = $this->summaryQuery($userId, $query->details);
		$this->applyFilters($qb, $query);
		$this->applyOrder($qb, $query);
		$qb->setFirstResult($query->offset)
			->setMaxResults($query->limit);
		return $this->fetchSummaries($qb, $query->details);
	}

	/** How many bookings match, on every page together. */
	public function countMatching(string $userId, BookingListQuery $query): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('b.id'))
			->from($this->getTableName(), 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		$this->applyFilters($qb, $query);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * The bookings one email created.
	 *
	 * @return list<BookingSummary>
	 */
	public function findSummariesBySourceMessage(string $userId, string $messageId): array {
		$qb = $this->summaryQuery($userId);
		$qb->andWhere($qb->expr()->eq('b.source_message_id', $qb->createNamedParameter($messageId)))
			->orderBy('b.id', 'ASC');
		return $this->fetchSummaries($qb);
	}

	/**
	 * Those of the given bookings that still exist.
	 *
	 * @param list<int> $ids
	 * @return list<BookingSummary>
	 */
	public function findSummariesByIds(string $userId, array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->summaryQuery($userId);
		$qb->andWhere($qb->expr()->in('b.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('b.id', 'ASC');
		return $this->fetchSummaries($qb);
	}

	/**
	 * A trip's bookings in the order they are travelled, undated ones last.
	 *
	 * @return list<BookingSummary>
	 */
	public function findSummariesByTrip(string $userId, int $tripId): array {
		$qb = $this->summaryQuery($userId);
		$qb->andWhere($qb->expr()->eq('b.trip_id', $qb->createNamedParameter($tripId, IQueryBuilder::PARAM_INT)));
		$this->orderNullsLast($qb, 'b.start_date', 'ASC');
		$qb->addOrderBy('b.id', 'ASC');
		return $this->fetchSummaries($qb);
	}

	/**
	 * The live bookings in any of these groups of maybe-duplicates, leaving out
	 * the bookings asked about.
	 *
	 * @param list<int> $groupIds
	 * @param list<int> $except
	 * @return list<BookingSummary>
	 */
	public function findLiveGroupMembers(string $userId, array $groupIds, array $except): array {
		if ($groupIds === []) {
			return [];
		}
		$qb = $this->summaryQuery($userId);
		$qb->andWhere($qb->expr()->in('b.duplicate_group_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($this->isLive($qb, 'b'))
			->orderBy('b.id', 'ASC');
		if ($except !== []) {
			$qb->andWhere($qb->expr()->notIn('b.id', $qb->createNamedParameter($except, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		return $this->fetchSummaries($qb);
	}

	/**
	 * The booking types this user has at least one booking of, sorted.
	 *
	 * @return list<string>
	 */
	public function findTypes(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('type')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('type', 'ASC');
		$result = $qb->executeQuery();
		/** @var list<array{type: string}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $row): string => $row['type'], $rows);
	}

	/**
	 * What each trip's bookings add up to. All linked bookings count, whatever
	 * their review state. A trip without bookings has no entry.
	 *
	 * Grouped by type as well and folded here, which avoids the databases'
	 * different spellings of GROUP_CONCAT.
	 *
	 * @return array<int, TripFacts> trip id => facts
	 */
	public function findTripFacts(string $userId, ?int $tripId = null): array {
		$qb = $this->db->getQueryBuilder();
		$start = $qb->getColumnName('start_date');
		$end = $qb->getColumnName('end_date');
		$qb->select('trip_id', 'type')
			->selectAlias($qb->createFunction('MIN(' . $start . ')'), 'span_start')
			// An end without a start does not place a booking, so it does not
			// extend the trip either.
			->selectAlias(
				$qb->createFunction('MAX(CASE WHEN ' . $start . ' IS NOT NULL THEN COALESCE(' . $end . ', ' . $start . ') END)'),
				'span_end',
			)
			->selectAlias($qb->func()->count('id'), 'booking_count')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($tripId === null
				? $qb->expr()->isNotNull('trip_id')
				: $qb->expr()->eq('trip_id', $qb->createNamedParameter($tripId, IQueryBuilder::PARAM_INT)))
			->groupBy('trip_id', 'type');
		$result = $qb->executeQuery();
		/** @var list<array{trip_id: string|int, type: string, span_start: ?string, span_end: ?string, booking_count: string|int}> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$facts = [];
		foreach ($rows as $row) {
			$id = (int)$row['trip_id'];
			$facts[$id] = ($facts[$id] ?? new TripFacts())->with(
				$row['type'],
				$row['span_start'] === null ? null : substr($row['span_start'], 0, 10),
				$row['span_end'] === null ? null : substr($row['span_end'], 0, 10),
				(int)$row['booking_count'],
			);
		}
		return $facts;
	}

	/** Every list column of one user's bookings, aliased `b`. */
	private function summaryQuery(string $userId, bool $withDetails = false): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		foreach (self::LIST_COLUMNS as $column) {
			$qb->addSelect('b.' . $column);
		}
		if ($withDetails) {
			$qb->addSelect('b.details');
		}
		$qb->selectAlias(
			$qb->createFunction('CASE WHEN ' . $this->hasPossibleDuplicate($qb) . ' THEN 1 ELSE 0 END'),
			'has_possible_duplicate',
		)
			->selectAlias(
				$qb->createFunction('CASE WHEN ' . $this->hasPendingUpdate($qb) . ' THEN 1 ELSE 0 END'),
				'has_pending_update',
			)
			->from($this->getTableName(), 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		return $qb;
	}

	/**
	 * @return list<BookingSummary>
	 */
	private function fetchSummaries(IQueryBuilder $qb, bool $withDetails = false): array {
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|bool|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$summaries = [];
		foreach ($rows as $row) {
			$duplicate = (int)$row['has_possible_duplicate'] === 1;
			$update = (int)$row['has_pending_update'] === 1;
			// Not columns of the entity, which refuses any it does not declare.
			unset($row['has_possible_duplicate'], $row['has_pending_update']);
			$summaries[] = new BookingSummary($this->mapRowToEntity($row), $duplicate, $update, $withDetails);
		}
		return $summaries;
	}

	private function applyFilters(IQueryBuilder $qb, BookingListQuery $query): void {
		switch ($query->filter) {
			case 'all':
				break;
			case 'visible':
				$qb->andWhere($this->isLive($qb, 'b'));
				break;
			case 'put_away':
				$qb->andWhere('NOT (' . $this->isLive($qb, 'b') . ')');
				break;
			case 'review':
				// Each of these is true of live bookings only.
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->eq('b.review_state', $qb->createNamedParameter(Booking::REVIEW_DRAFT)),
					$this->hasPossibleDuplicate($qb),
					$this->hasPendingUpdate($qb),
				));
				break;
			case 'settled':
				$qb->andWhere($qb->expr()->eq('b.review_state', $qb->createNamedParameter(Booking::REVIEW_CONFIRMED)))
					->andWhere('NOT ' . $this->hasPossibleDuplicate($qb))
					->andWhere('NOT ' . $this->hasPendingUpdate($qb));
				break;
		}

		if ($query->type !== null) {
			$qb->andWhere($qb->expr()->eq('b.type', $qb->createNamedParameter($query->type)));
		}

		if ($query->tripScope === BookingListQuery::TRIP_NONE) {
			$qb->andWhere($qb->expr()->isNull('b.trip_id'));
		} elseif ($query->tripScope !== null) {
			$linked = $qb->expr()->eq('b.trip_id', $qb->createNamedParameter($query->tripId, IQueryBuilder::PARAM_INT));
			// Linkable: only a confirmed booking can join a trip, but one already
			// in it is listed whatever its state, or it could not be taken out.
			$qb->andWhere($query->tripScope === BookingListQuery::TRIP_LINKED ? $linked : $qb->expr()->orX(
				$linked,
				$qb->expr()->andX(
					$qb->expr()->isNull('b.trip_id'),
					$qb->expr()->eq('b.review_state', $qb->createNamedParameter(Booking::REVIEW_CONFIRMED)),
				),
			));
		}

		if ($query->from !== null && $query->to !== null) {
			// Whole days, as bounds on the instant: cutting the column down to its
			// date would need a cast on PostgreSQL and could not use the index.
			$dayAfter = (new \DateTime($query->to))->modify('+1 day');
			$qb->andWhere($qb->expr()->lt('b.start_date', $qb->createNamedParameter($dayAfter, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
				->andWhere($this->endsOnOrAfter($qb, $query->from));
		}
	}

	private function applyOrder(IQueryBuilder $qb, BookingListQuery $query): void {
		$direction = $query->direction === 'asc' ? 'ASC' : 'DESC';
		switch ($query->sort) {
			case 'travel':
				if ($query->direction === 'smart' && $query->today !== null) {
					$this->orderFromToday($qb, $query->today);
				} else {
					$this->orderNullsLast($qb, 'b.start_date', $direction);
				}
				break;
			case 'added':
				$this->orderNullsLast($qb, 'b.created_at', $direction);
				break;
			case 'trip':
				$qb->leftJoin('b', 'travelmanager_trips', 't', $qb->expr()->andX(
					$qb->expr()->eq('t.id', 'b.trip_id'),
					$qb->expr()->eq('t.user_id', 'b.user_id'),
				));
				$this->orderTextBlanksLast($qb, 't.name', $direction);
				break;
			case 'title':
				$this->orderTextBlanksLast($qb, 'b.title', $direction);
				break;
			case 'provider':
				$this->orderTextBlanksLast($qb, 'b.provider', $direction);
				break;
			case 'reference':
				$this->orderTextBlanksLast($qb, 'b.booking_reference', $direction);
				break;
			case 'type':
				$qb->addOrderBy('b.type', $direction);
				break;
			case 'reviewState':
				$qb->addOrderBy('b.review_state', $direction);
				break;
		}
		// Without a tie-break, rows that compare equal may swap between two pages,
		// so one is shown twice and another never.
		$qb->addOrderBy('b.id', 'ASC');
	}

	/**
	 * What is under way or coming up first, soonest first; then the past, most
	 * recent first; undated bookings last, newest first. A booking is past only
	 * once it has ended: a stay that began yesterday is current.
	 *
	 * Each group's order is its own sort key that is NULL for every row outside
	 * the group, since one key cannot run in two directions.
	 */
	private function orderFromToday(IQueryBuilder $qb, string $today): void {
		$start = $qb->getColumnName('b.start_date');
		// Built anew for each key: not every driver lets a statement use one named
		// parameter twice.
		$current = fn (): string => $this->endsOnOrAfter($qb, $today);
		$keys = [
			['CASE WHEN ' . $start . ' IS NULL THEN 2 WHEN ' . $current() . ' THEN 0 ELSE 1 END', 'ASC'],
			['CASE WHEN ' . $current() . ' THEN ' . $start . ' END', 'ASC'],
			['CASE WHEN NOT (' . $current() . ') THEN ' . $start . ' END', 'DESC'],
			['CASE WHEN ' . $start . ' IS NULL THEN ' . $qb->getColumnName('b.created_at') . ' END', 'DESC'],
		];
		foreach ($keys as [$expression, $direction]) {
			$qb->addOrderBy($qb->createFunction($expression), $direction);
		}
	}

	/** Whether booking `b` is still running on the given day or starts later. */
	private function endsOnOrAfter(IQueryBuilder $qb, string $day): string {
		return 'COALESCE(' . $qb->getColumnName('b.end_date') . ', ' . $qb->getColumnName('b.start_date') . ') >= '
			. (string)$qb->createNamedParameter(new \DateTime($day), IQueryBuilder::PARAM_DATETIME_MUTABLE);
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
	 * Case-insensitive, with rows that have no text last in both directions.
	 *
	 * @param 'ASC'|'DESC' $direction
	 */
	private function orderTextBlanksLast(IQueryBuilder $qb, string $column, string $direction): void {
		$text = 'NULLIF(' . $qb->getColumnName($column) . ', \'\')';
		$qb->addOrderBy($qb->createFunction('CASE WHEN ' . $text . ' IS NULL THEN 1 ELSE 0 END'), 'ASC')
			->addOrderBy($qb->createFunction('LOWER(' . $text . ')'), $direction);
	}

	/** Not put away: the user has neither discarded nor archived it. */
	private function isLive(IQueryBuilder $qb, string $alias): string {
		return $qb->getColumnName($alias . '.review_state')
			. ' NOT IN (\'' . Booking::REVIEW_DISCARDED . '\', \'' . Booking::REVIEW_ARCHIVED . '\')';
	}

	/**
	 * Whether live booking `b` has another live booking in its group. A group
	 * whose other members were all put away asks nothing of the user any more.
	 */
	private function hasPossibleDuplicate(IQueryBuilder $qb): string {
		$other = $this->db->getQueryBuilder();
		$other->select('d.id')
			->from($this->getTableName(), 'd')
			->where($other->expr()->eq('d.user_id', 'b.user_id'))
			->andWhere($other->expr()->eq('d.duplicate_group_id', 'b.duplicate_group_id'))
			->andWhere($other->expr()->neq('d.id', 'b.id'))
			->andWhere($this->isLive($other, 'd'));
		return '(' . $qb->expr()->isNotNull('b.duplicate_group_id')
			. ' AND ' . $this->isLive($qb, 'b')
			. ' AND EXISTS (' . $other->getSQL() . '))';
	}

	/** Whether live booking `b` has an update the user has yet to decide on. */
	private function hasPendingUpdate(IQueryBuilder $qb): string {
		$update = $this->db->getQueryBuilder();
		$update->select('u.id')
			->from('travelmanager_updates', 'u')
			->where($update->expr()->eq('u.user_id', 'b.user_id'))
			->andWhere($update->expr()->eq('u.booking_id', 'b.id'))
			->andWhere($update->getColumnName('u.state') . ' = \'' . BookingUpdate::STATE_PENDING . '\'');
		return '(' . $this->isLive($qb, 'b') . ' AND EXISTS (' . $update->getSQL() . '))';
	}
}
