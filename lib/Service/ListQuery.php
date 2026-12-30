<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Service\Dto\BookingListQuery;
use OCA\TravelManager\Service\Dto\MessageListQuery;

/**
 * Reads the parameters of the two paged lists. Pure: the mappers turn the result
 * into SQL.
 *
 * An unknown filter, sort or direction is refused rather than replaced by a
 * default: a list that quietly ignores its filter shows the wrong rows and looks
 * right. Only `offset` and `limit` are clamped, where the intent is clear.
 *
 * Literal strings rather than Booking::REVIEW_* and friends, so this needs no
 * OCP stubs; ListQueryTest checks them against the constants.
 */
final class ListQuery {
	public const DEFAULT_LIMIT = 100;
	public const MAX_LIMIT = 500;

	public const BOOKING_FILTERS = [
		'all',
		// The three below share out every booking, each in exactly one: what asks
		// for the user, what is confirmed and asks nothing, what is put away.
		'review', 'settled', 'put_away',
		// Everything not put away, for the calendar.
		'visible',
	];
	public const BOOKING_SORTS = ['travel', 'added', 'title', 'trip', 'type', 'provider', 'reference', 'reviewState'];

	public const MESSAGE_FILTERS = [
		'all',
		// Every message is in exactly one of these.
		'waiting', 'attention', 'bookings', 'no_booking', 'discarded',
	];
	public const MESSAGE_SORTS = ['received', 'processed', 'attempts', 'subject', 'sender', 'status'];

	/** Sorts whose natural first reading is newest or most first. */
	private const DESCENDING = ['travel', 'added', 'received', 'processed', 'attempts'];

	/**
	 * @param string|null $trip a trip id, `none`, or `link:<id>` for a trip's own
	 *                          bookings plus the confirmed ones that could join it
	 * @param string|null $today the client's local date, required by the smart order
	 * @throws \InvalidArgumentException
	 */
	public static function bookings(
		?string $filter = null,
		?string $type = null,
		?string $trip = null,
		?string $sort = null,
		?string $direction = null,
		?string $today = null,
		?string $from = null,
		?string $to = null,
		bool $details = false,
		?int $offset = null,
		?int $limit = null,
	): BookingListQuery {
		[$tripScope, $tripId] = self::trip($trip);

		if (($from === null) !== ($to === null)) {
			throw new \InvalidArgumentException('from and to must be given together');
		}
		$isRange = $from !== null && $to !== null;
		if ($isRange) {
			self::date('from', $from);
			self::date('to', $to);
			if ($from > $to) {
				throw new \InvalidArgumentException('from must not be after to');
			}
		} elseif ($details) {
			throw new \InvalidArgumentException('details are only returned for a date range');
		}

		if ($today !== null) {
			self::date('today', $today);
		}
		$sort = self::oneOf('sort', $sort ?? 'travel', self::BOOKING_SORTS);
		if ($direction === null) {
			// The default order needs a date only the client knows, so a request
			// that names neither an order nor a date gets the plain chronology.
			$direction = match (true) {
				$isRange && $sort === 'travel' => 'asc',
				$sort === 'travel' && $today !== null => 'smart',
				default => self::defaultDirection($sort),
			};
		}
		self::oneOf('direction', $direction, $sort === 'travel' ? ['asc', 'desc', 'smart'] : ['asc', 'desc']);
		if ($direction === 'smart' && $today === null) {
			throw new \InvalidArgumentException('today is required for the smart order');
		}

		if ($type === 'all') {
			$type = null;
		}
		if ($type !== null && preg_match('/^[a-z_]{1,32}$/', $type) !== 1) {
			throw new \InvalidArgumentException('Unknown type: ' . $type);
		}

		return new BookingListQuery(
			self::oneOf('filter', $filter ?? 'all', self::BOOKING_FILTERS),
			$type,
			$tripScope,
			$tripId,
			$sort,
			$direction,
			$today,
			$from,
			$to,
			$details,
			self::offset($offset),
			self::limit($limit, $isRange ? self::MAX_LIMIT : self::DEFAULT_LIMIT),
		);
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public static function messages(
		?string $filter = null,
		?string $sort = null,
		?string $direction = null,
		?int $offset = null,
		?int $limit = null,
	): MessageListQuery {
		$sort = self::oneOf('sort', $sort ?? 'received', self::MESSAGE_SORTS);
		return new MessageListQuery(
			self::oneOf('filter', $filter ?? 'all', self::MESSAGE_FILTERS),
			$sort,
			self::oneOf('direction', $direction ?? self::defaultDirection($sort), ['asc', 'desc']),
			self::offset($offset),
			self::limit($limit, self::DEFAULT_LIMIT),
		);
	}

	private static function defaultDirection(string $sort): string {
		return in_array($sort, self::DESCENDING, true) ? 'desc' : 'asc';
	}

	/**
	 * @param list<string> $allowed
	 */
	private static function oneOf(string $name, string $value, array $allowed): string {
		if (!in_array($value, $allowed, true)) {
			throw new \InvalidArgumentException('Unknown ' . $name . ': ' . $value);
		}
		return $value;
	}

	/**
	 * @return array{0: BookingListQuery::TRIP_*|null, 1: int|null}
	 */
	private static function trip(?string $trip): array {
		if ($trip === null) {
			return [null, null];
		}
		if ($trip === 'none') {
			return [BookingListQuery::TRIP_NONE, null];
		}
		if (preg_match('/^(link:)?([1-9]\d{0,17})$/', $trip, $match) !== 1) {
			throw new \InvalidArgumentException('Unknown trip: ' . $trip);
		}
		return [
			$match[1] === '' ? BookingListQuery::TRIP_LINKED : BookingListQuery::TRIP_LINKABLE,
			(int)$match[2],
		];
	}

	/** Refuses anything but a real calendar date written as YYYY-MM-DD. */
	private static function date(string $name, string $value): void {
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) !== 1
			|| !checkdate((int)$match[2], (int)$match[3], (int)$match[1])) {
			throw new \InvalidArgumentException($name . ' must be a date as YYYY-MM-DD');
		}
	}

	private static function offset(?int $offset): int {
		return max(0, $offset ?? 0);
	}

	private static function limit(?int $limit, int $default): int {
		return min(self::MAX_LIMIT, max(1, $limit ?? $default));
	}
}
