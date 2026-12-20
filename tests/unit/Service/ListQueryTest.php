<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\Dto\BookingListQuery;
use OCA\TravelManager\Service\ListQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading list parameters. Pure, so it runs under the standalone bootstrap. What
 * the resulting query selects is tests/integration/Db's job.
 */
final class ListQueryTest extends TestCase {
	public function testAcceptsEveryBookingFilterAndSort(): void {
		foreach (ListQuery::BOOKING_FILTERS as $filter) {
			self::assertSame($filter, ListQuery::bookings(filter: $filter)->filter);
		}
		foreach (ListQuery::BOOKING_SORTS as $sort) {
			foreach (['asc', 'desc'] as $direction) {
				$query = ListQuery::bookings(sort: $sort, direction: $direction);
				self::assertSame([$sort, $direction], [$query->sort, $query->direction]);
			}
		}
	}

	public function testAcceptsEveryMessageFilterAndSort(): void {
		foreach (ListQuery::MESSAGE_FILTERS as $filter) {
			self::assertSame($filter, ListQuery::messages(filter: $filter)->filter);
		}
		foreach (ListQuery::MESSAGE_SORTS as $sort) {
			foreach (['asc', 'desc'] as $direction) {
				$query = ListQuery::messages(sort: $sort, direction: $direction);
				self::assertSame([$sort, $direction], [$query->sort, $query->direction]);
			}
		}
	}

	public function testMessagesOpenNewestFirst(): void {
		$query = ListQuery::messages();
		self::assertSame(['all', 'received', 'desc', 0, 100], [$query->filter, $query->sort, $query->direction, $query->offset, $query->limit]);
		self::assertSame('asc', ListQuery::messages(sort: 'subject')->direction);
	}

	public function testBookingsOpenOnTheSmartOrderOnceTheClientSaysWhatDayItIs(): void {
		self::assertSame('smart', ListQuery::bookings(today: '2026-08-14')->direction);
		// The smart order cannot be had without a date, and a bare request is
		// not an error.
		self::assertSame('desc', ListQuery::bookings()->direction);
		self::assertSame('asc', ListQuery::bookings(sort: 'title', today: '2026-08-14')->direction);
	}

	public function testSmartNeedsToday(): void {
		$this->expectException(\InvalidArgumentException::class);
		ListQuery::bookings(sort: 'travel', direction: 'smart');
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function refusedBookingParameters(): array {
		return [
			'filter' => [['filter' => 'nope']],
			'empty filter' => [['filter' => '']],
			'sort' => [['sort' => 'details']],
			'direction' => [['direction' => 'sideways']],
			'smart on another column' => [['sort' => 'title', 'direction' => 'smart', 'today' => '2026-08-14']],
			'type' => [['type' => 'Flight!']],
			'trip' => [['trip' => 'seven']],
			'trip zero' => [['trip' => '0']],
			'trip link without id' => [['trip' => 'link:']],
			'today with a time' => [['today' => '2026-08-14T00:00:00']],
			'today not a date' => [['today' => '2026-02-30']],
			'today with a newline' => [['today' => "2026-08-14\n"]],
			'from alone' => [['from' => '2026-08-01']],
			'to alone' => [['to' => '2026-08-01']],
			'range backwards' => [['from' => '2026-08-02', 'to' => '2026-08-01']],
			'range malformed' => [['from' => '2026-8-1', 'to' => '2026-08-02']],
			'details without a range' => [['details' => true]],
		];
	}

	/**
	 * @param array<string, mixed> $parameters
	 */
	#[DataProvider('refusedBookingParameters')]
	public function testRefusesWhatItDoesNotKnowRatherThanIgnoringIt(array $parameters): void {
		$this->expectException(\InvalidArgumentException::class);
		ListQuery::bookings(...$parameters);
	}

	public function testRefusesUnknownMessageParameters(): void {
		foreach ([['filter' => 'draft'], ['sort' => 'travel'], ['direction' => 'smart']] as $parameters) {
			try {
				ListQuery::messages(...$parameters);
				self::fail('Accepted ' . json_encode($parameters));
			} catch (\InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function testClampsPaging(): void {
		foreach ([[-5, 0], [0, 0], [300, 300]] as [$given, $expected]) {
			self::assertSame($expected, ListQuery::messages(offset: $given)->offset);
			self::assertSame($expected, ListQuery::bookings(offset: $given)->offset);
		}
		foreach ([[-1, 1], [0, 1], [1, 1], [500, 500], [501, 500]] as [$given, $expected]) {
			self::assertSame($expected, ListQuery::messages(limit: $given)->limit);
			self::assertSame($expected, ListQuery::bookings(limit: $given)->limit);
		}
	}

	public function testReadsTheTripScopes(): void {
		$scope = static function (?string $trip): array {
			$query = ListQuery::bookings(trip: $trip);
			return [$query->tripScope, $query->tripId];
		};
		self::assertSame([null, null], $scope(null));
		self::assertSame([BookingListQuery::TRIP_NONE, null], $scope('none'));
		self::assertSame([BookingListQuery::TRIP_LINKED, 7], $scope('7'));
		self::assertSame([BookingListQuery::TRIP_LINKABLE, 7], $scope('link:7'));
	}

	public function testAllIsNoTypeFilter(): void {
		self::assertNull(ListQuery::bookings(type: 'all')->type);
		self::assertSame('car_rental', ListQuery::bookings(type: 'car_rental')->type);
	}

	public function testARangeIsAChronologyWithRoomForAWholeMonth(): void {
		$query = ListQuery::bookings(filter: 'visible', from: '2026-08-01', to: '2026-08-01', details: true);
		self::assertSame(['travel', 'asc', 500, true], [$query->sort, $query->direction, $query->limit, $query->details]);
		self::assertSame(20, ListQuery::bookings(from: '2026-08-01', to: '2026-08-31', limit: 20)->limit);
	}
}
