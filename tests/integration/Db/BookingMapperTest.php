<?php

declare(strict_types=1);

namespace Integration\Db;

use OCA\TravelManager\Service\ListQuery;

// Tests have no autoloader, and PHPUnit loads files in alphabetical order.
require_once __DIR__ . '/MapperTestCase.php';

final class BookingMapperTest extends MapperTestCase {
	private const TODAY = '2026-08-14';

	/**
	 * Ids of one page, having checked that the total agrees with the filter.
	 *
	 * @return list<int>
	 */
	private function listed(mixed ...$parameters): array {
		$query = ListQuery::bookings(...$parameters);
		$ids = self::ids($this->bookings->findPage(self::USER, $query));
		self::assertSame(count($ids), $this->bookings->countMatching(self::USER, $query));
		return $ids;
	}

	/** @return list<int> */
	private function smart(): array {
		return $this->listed(sort: 'travel', direction: 'smart', today: self::TODAY);
	}

	public function testSmartOrderPutsTheNextTripFirstThenThePastThenUndated(): void {
		$undatedOld = $this->booking(['createdAt' => '2026-01-01 00:00:00']);
		$longPast = $this->booking(['startDate' => '2025-03-01 10:00:00']);
		$later = $this->booking(['startDate' => '2026-12-01 10:00:00']);
		$undatedNew = $this->booking(['createdAt' => '2026-02-01 00:00:00']);
		$justPast = $this->booking(['startDate' => '2026-08-01 10:00:00']);
		$next = $this->booking(['startDate' => '2026-08-20 10:00:00']);

		self::assertSame([$next, $later, $justPast, $longPast, $undatedNew, $undatedOld], $this->smart());
	}

	public function testABookingIsPastOnlyOnceItHasEnded(): void {
		$endedYesterday = $this->booking(['startDate' => '2026-08-10 15:00:00', 'endDate' => '2026-08-13 23:59:00']);
		$tomorrow = $this->booking(['startDate' => '2026-08-15 08:00:00']);
		$endsToday = $this->booking(['startDate' => '2026-08-12 15:00:00', 'endDate' => '2026-08-14 00:00:00']);
		$earlierToday = $this->booking(['startDate' => '2026-08-14 00:00:00']);

		self::assertSame([$endsToday, $earlierToday, $tomorrow, $endedYesterday], $this->smart());
	}

	public function testPlainChronologyKeepsUndatedLastBothWays(): void {
		$undated = $this->booking();
		$late = $this->booking(['startDate' => '2026-12-01 10:00:00']);
		$early = $this->booking(['startDate' => '2026-03-01 10:00:00']);

		self::assertSame([$late, $early, $undated], $this->listed(sort: 'travel', direction: 'desc'));
		self::assertSame([$early, $late, $undated], $this->listed(sort: 'travel', direction: 'asc'));
	}

	public function testSortsTextWithoutCaseAndBlanksLastBothWays(): void {
		$b = $this->booking(['provider' => 'booking.com', 'title' => 'b', 'bookingReference' => 'b2']);
		$none = $this->booking(['provider' => null]);
		$a = $this->booking(['provider' => 'Avis', 'title' => 'A', 'bookingReference' => 'A1']);
		$empty = $this->booking(['provider' => '', 'title' => '', 'bookingReference' => '']);
		$c = $this->booking(['provider' => 'Condor', 'title' => 'C', 'bookingReference' => 'C3']);

		foreach (['provider', 'title', 'reference'] as $sort) {
			self::assertSame([$a, $b, $c, $none, $empty], $this->listed(sort: $sort, direction: 'asc'), $sort);
			self::assertSame([$c, $b, $a, $none, $empty], $this->listed(sort: $sort, direction: 'desc'), $sort);
		}
	}

	public function testSortsByTripNameWithUnlinkedLast(): void {
		$zermatt = $this->trip('Zermatt');
		$athens = $this->trip('athens');
		$unlinked = $this->booking();
		$z = $this->booking(['tripId' => $zermatt]);
		$a = $this->booking(['tripId' => $athens]);

		self::assertSame([$a, $z, $unlinked], $this->listed(sort: 'trip', direction: 'asc'));
		self::assertSame([$z, $a, $unlinked], $this->listed(sort: 'trip', direction: 'desc'));
	}

	public function testSortsByAddedTypeAndReviewState(): void {
		$first = $this->booking(['createdAt' => '2026-01-01 00:00:00', 'type' => 'train', 'reviewState' => 'draft']);
		$second = $this->booking(['createdAt' => '2026-01-02 00:00:00', 'type' => 'bus', 'reviewState' => 'archived']);

		self::assertSame([$second, $first], $this->listed(sort: 'added'));
		self::assertSame([$second, $first], $this->listed(sort: 'type'));
		self::assertSame([$second, $first], $this->listed(sort: 'reviewState'));
	}

	public function testPagesCoverEveryRowOnceEvenWhenAllCompareEqual(): void {
		$expected = [];
		for ($i = 0; $i < 23; $i++) {
			$expected[] = $this->booking(['startDate' => '2026-09-01 10:00:00', 'title' => 'same']);
		}
		foreach (ListQuery::BOOKING_SORTS as $sort) {
			$seen = [];
			for ($offset = 0; $offset < 23; $offset += 5) {
				$query = ListQuery::bookings(sort: $sort, today: self::TODAY, offset: $offset, limit: 5);
				$seen = [...$seen, ...self::ids($this->bookings->findPage(self::USER, $query))];
				self::assertSame(23, $this->bookings->countMatching(self::USER, $query));
			}
			self::assertSame($expected, $seen, $sort);
		}
	}

	public function testFiltersByReviewStateAndType(): void {
		$draft = $this->booking(['reviewState' => 'draft']);
		// Cancelled by the provider, kept by the user: the two are independent.
		$confirmed = $this->booking(['reviewState' => 'confirmed', 'status' => 'cancelled', 'type' => 'train']);
		$discarded = $this->booking(['reviewState' => 'discarded']);
		$archived = $this->booking(['reviewState' => 'archived']);

		self::assertSame([$draft, $confirmed, $discarded, $archived], $this->listed());
		self::assertSame([$draft], $this->listed(filter: 'review'));
		self::assertSame([$confirmed], $this->listed(filter: 'settled'));
		self::assertSame([$discarded, $archived], $this->listed(filter: 'put_away'));
		self::assertSame([$draft, $confirmed], $this->listed(filter: 'visible'));
		self::assertSame([$confirmed], $this->listed(type: 'train'));
		self::assertSame([], $this->listed(filter: 'review', type: 'train'));
		self::assertSame(['flight', 'train'], $this->bookings->findTypes(self::USER));
	}

	public function testMarksOnlyBookingsThatStillHaveALivePartner(): void {
		$one = $this->booking(['duplicateGroupId' => 1]);
		$two = $this->booking(['duplicateGroupId' => 1, 'reviewState' => 'draft']);
		$discardedThird = $this->booking(['duplicateGroupId' => 1, 'reviewState' => 'discarded']);
		// Their only partner was put away, so there is nothing left to settle.
		$alone = $this->booking(['duplicateGroupId' => 2]);
		$archived = $this->booking(['duplicateGroupId' => 2, 'reviewState' => 'archived']);
		$plain = $this->booking();
		// Another user's booking in a group of the same number is no partner.
		$this->booking(['duplicateGroupId' => 2], self::OTHER);

		// A draft that is also a possible duplicate is in the queue once.
		self::assertSame([$one, $two], $this->listed(filter: 'review'));
		self::assertSame(2, $this->bookings->countMatching(self::USER, ListQuery::bookings(filter: 'review')));
		self::assertSame([$alone, $plain], $this->listed(filter: 'settled'));
		self::assertSame([$discardedThird, $archived], $this->listed(filter: 'put_away'));
		$marked = array_filter(
			$this->bookings->findPage(self::USER, ListQuery::bookings()),
			static fn (\JsonSerializable $row): bool => $row->jsonSerialize()['hasPossibleDuplicate'],
		);
		self::assertSame([$one, $two], self::ids(array_values($marked)));

		self::assertSame([$two], self::ids($this->bookings->findLiveGroupMembers(self::USER, [1], [$one])));
		self::assertSame([$one, $two], self::ids($this->bookings->findLiveGroupMembers(self::USER, [1], [])));
		self::assertSame([], $this->bookings->findLiveGroupMembers(self::USER, [], []));
		self::assertNotContains($discardedThird, self::ids($this->bookings->findLiveGroupMembers(self::USER, [1], [])));
	}

	public function testAnUpdateToDecideOnPutsALiveBookingInReview(): void {
		$pending = $this->booking();
		$everything = $this->booking(['reviewState' => 'draft', 'duplicateGroupId' => 1]);
		$partner = $this->booking(['duplicateGroupId' => 1]);
		$decided = $this->booking();
		$archived = $this->booking(['reviewState' => 'archived']);
		$discarded = $this->booking(['reviewState' => 'discarded']);
		$theirs = $this->booking();
		foreach ([$pending, $pending, $everything, $archived, $discarded] as $booking) {
			$this->update($booking);
		}
		$this->update($decided, ['state' => 'applied']);
		$this->update($decided, ['state' => 'rejected']);
		// Another user's row is no reason, whatever booking it names.
		$this->update($theirs, [], self::OTHER);

		// Two updates, or three reasons at once, list a booking once.
		self::assertSame([$pending, $everything, $partner], $this->listed(filter: 'review'));
		self::assertSame([$decided, $theirs], $this->listed(filter: 'settled'));
		self::assertSame([$archived, $discarded], $this->listed(filter: 'put_away'));
		$marked = array_filter(
			$this->bookings->findPage(self::USER, ListQuery::bookings()),
			static fn (\JsonSerializable $row): bool => $row->jsonSerialize()['hasPendingUpdate'],
		);
		self::assertSame([$pending, $everything], self::ids(array_values($marked)));
	}

	public function testEveryBookingIsInExactlyOneOfTheThreeChips(): void {
		foreach (['draft', 'confirmed', 'discarded', 'archived'] as $index => $reviewState) {
			foreach ([null, $index + 1] as $group) {
				foreach ([false, true] as $hasUpdate) {
					$booking = $this->booking(['reviewState' => $reviewState, 'duplicateGroupId' => $group]);
					$hasUpdate && $this->update($booking);
				}
			}
		}
		$shared = [...$this->listed(filter: 'review'), ...$this->listed(filter: 'settled'), ...$this->listed(filter: 'put_away')];
		sort($shared);
		self::assertSame($this->listed(), $shared);
	}

	public function testTripScopes(): void {
		$trip = $this->trip('Here');
		$elsewhere = $this->trip('Elsewhere');
		$member = $this->booking(['tripId' => $trip]);
		// Linked once, then sent back to draft: listed, so it can be unlinked.
		$draftMember = $this->booking(['tripId' => $trip, 'reviewState' => 'draft']);
		$this->booking(['tripId' => $elsewhere]);
		$free = $this->booking();
		$freeDraft = $this->booking(['reviewState' => 'draft']);

		self::assertSame([$member, $draftMember], $this->listed(trip: (string)$trip));
		self::assertSame([$free, $freeDraft], $this->listed(trip: 'none'));
		self::assertSame([$member, $draftMember, $free], $this->listed(trip: 'link:' . $trip));
	}

	public function testRangeTakesWhatOverlapsItInclusiveAtBothEdges(): void {
		$this->booking(['startDate' => '2026-07-20 10:00:00', 'endDate' => '2026-07-31 23:59:59']);
		$endsOnFirstDay = $this->booking(['startDate' => '2026-07-20 10:00:00', 'endDate' => '2026-08-01 00:00:00']);
		$around = $this->booking(['startDate' => '2026-07-25 10:00:00', 'endDate' => '2026-09-25 10:00:00']);
		$noEnd = $this->booking(['startDate' => '2026-08-10 10:00:00']);
		$startsOnLastDay = $this->booking(['startDate' => '2026-08-31 23:59:59', 'endDate' => '2026-09-04 10:00:00']);
		$this->booking(['startDate' => '2026-09-01 00:00:00']);
		$this->booking();

		self::assertSame(
			[$endsOnFirstDay, $around, $noEnd, $startsOnLastDay],
			$this->listed(from: '2026-08-01', to: '2026-08-31'),
		);
	}

	public function testDetailsComeOnlyWhenAskedFor(): void {
		$this->booking(['startDate' => '2026-08-10 10:00:00', 'details' => '{"segments":[{"origin":"AMS"}]}']);
		$plain = $this->bookings->findPage(self::USER, ListQuery::bookings())[0]->jsonSerialize();
		self::assertArrayNotHasKey('details', $plain);

		$query = ListQuery::bookings(from: '2026-08-01', to: '2026-08-31', details: true);
		$detailed = $this->bookings->findPage(self::USER, $query)[0]->jsonSerialize();
		self::assertSame(['segments' => [['origin' => 'AMS']]], $detailed['details'] ?? null);
		self::assertSame('2026-08-10T10:00:00', $detailed['startDate']);
	}

	public function testTripFactsCoverEveryLinkedBooking(): void {
		$trip = $this->trip('Busy');
		$empty = $this->trip('Empty');
		$undated = $this->trip('Undated');
		$this->booking(['tripId' => $trip, 'startDate' => '2026-03-02 10:00:00', 'endDate' => '2026-03-05 10:00:00']);
		$this->booking(['tripId' => $trip, 'startDate' => '2026-03-01 10:00:00', 'endDate' => '2026-03-01 12:00:00', 'reviewState' => 'archived']);
		// No end date: its start still extends the trip.
		$this->booking(['tripId' => $trip, 'type' => 'accommodation', 'startDate' => '2026-03-09 10:00:00']);
		// An end without a start places nothing.
		$this->booking(['tripId' => $trip, 'type' => 'bus', 'endDate' => '2026-04-01 10:00:00']);
		$this->booking(['tripId' => $undated]);

		$facts = $this->bookings->findTripFacts(self::USER);
		self::assertSame('2026-03-01', $facts[$trip]->spanStart);
		self::assertSame('2026-03-09', $facts[$trip]->spanEnd);
		self::assertSame(['accommodation', 'bus', 'flight'], $facts[$trip]->bookingTypes);
		self::assertSame(4, $facts[$trip]->bookingCount);
		self::assertNull($facts[$undated]->spanStart);
		self::assertNull($facts[$undated]->spanEnd);
		self::assertSame(1, $facts[$undated]->bookingCount);
		self::assertArrayNotHasKey($empty, $facts);

		self::assertEquals([$trip => $facts[$trip]], $this->bookings->findTripFacts(self::USER, $trip));
	}

	public function testATripsBookingsComeInTravelOrder(): void {
		$trip = $this->trip('Ordered');
		$undated = $this->booking(['tripId' => $trip]);
		$return = $this->booking(['tripId' => $trip, 'startDate' => '2026-03-09 10:00:00']);
		$outbound = $this->booking(['tripId' => $trip, 'startDate' => '2026-03-01 10:00:00']);

		self::assertSame([$outbound, $return, $undated], self::ids($this->bookings->findSummariesByTrip(self::USER, $trip)));
	}

	public function testFindsBookingsByTheirSourceAndById(): void {
		$flight = $this->booking(['sourceMessageId' => '<a@example.com>']);
		$hotel = $this->booking(['sourceMessageId' => '<a@example.com>', 'type' => 'accommodation']);
		$this->booking(['sourceMessageId' => '<b@example.com>']);

		self::assertSame([$flight, $hotel], self::ids($this->bookings->findSummariesBySourceMessage(self::USER, '<a@example.com>')));
		self::assertSame([$hotel], self::ids($this->bookings->findSummariesByIds(self::USER, [$hotel, 999999999])));
		self::assertSame([], $this->bookings->findSummariesByIds(self::USER, []));
	}

	public function testNothingOfAnotherUserIsReachable(): void {
		$trip = $this->trip('Theirs', self::OTHER);
		$theirs = $this->booking([
			'tripId' => $trip,
			'startDate' => '2026-08-10 10:00:00',
			'sourceMessageId' => '<theirs@example.com>',
			'duplicateGroupId' => 5,
		], self::OTHER);

		foreach (ListQuery::BOOKING_FILTERS as $filter) {
			self::assertSame([], $this->listed(filter: $filter));
		}
		self::assertSame([], $this->listed(trip: (string)$trip));
		self::assertSame([], $this->listed(trip: 'link:' . $trip));
		self::assertSame([], $this->listed(from: '2026-08-01', to: '2026-08-31'));
		self::assertSame([], $this->bookings->findTypes(self::USER));
		self::assertSame([], $this->bookings->findTripFacts(self::USER));
		self::assertSame([], $this->bookings->findTripFacts(self::USER, $trip));
		self::assertSame([], $this->bookings->findSummariesByTrip(self::USER, $trip));
		self::assertSame([], $this->bookings->findSummariesByIds(self::USER, [$theirs]));
		self::assertSame([], $this->bookings->findSummariesBySourceMessage(self::USER, '<theirs@example.com>'));
		self::assertSame([], $this->bookings->findLiveGroupMembers(self::USER, [5], []));
	}
}
