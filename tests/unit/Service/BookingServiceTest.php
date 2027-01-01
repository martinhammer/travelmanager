<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\TripMapper;
use OCA\TravelManager\Service\BookingMatcher;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\BookingUpdateService;
use OCA\TravelManager\Service\Dto\BookingMatch;
use OCA\TravelManager\Service\Dto\ExtractedBooking;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\ExtractionIssue;
use OCA\TravelManager\Service\Dto\ProposedUpdates;
use OCA\TravelManager\Service\Dto\UndatedBooking;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A message creates a booking, and what a later one says about a booking the user
 * already has is handed on as an update instead of written: what becomes of that is
 * BookingUpdateServiceTest's. Which bookings count as the same one is BookingMatcherTest\'s job —
 * the real matcher is used here rather than a mock so the two cannot drift, and
 * the candidate list is what the mapper mock controls.
 *
 * Needs a Nextcloud server checkout to run (mocks QBMapper/OCP types) — see §7
 * of CLAUDE.md.
 */
final class BookingServiceTest extends TestCase {
	private BookingMapper&MockObject $bookingMapper;
	private BookingUpdateMapper&MockObject $updateMapper;
	private BookingUpdateService&MockObject $updateService;
	private ProposedUpdates $proposed;
	private IDBConnection&MockObject $db;
	private BookingService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->proposed = new ProposedUpdates();
		$this->bookingMapper = $this->createMock(BookingMapper::class);
		// As the database does: an inserted booking comes back with an id, which
		// applyExtraction relies on to keep a call's own bookings apart. Tests
		// that check what was inserted add their own expectation on top.
		$nextId = 100;
		$this->bookingMapper->method('insert')->willReturnCallback(static function (Booking $booking) use (&$nextId): Booking {
			$booking->setId($nextId++);
			return $booking;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime());
		$this->db = $this->createMock(IDBConnection::class);
		$this->updateMapper = $this->createMock(BookingUpdateMapper::class);

		$this->updateService = $this->createMock(BookingUpdateService::class);
		$this->updateService->method('propose')->willReturnCallback(fn (): ProposedUpdates => $this->proposed);

		$this->service = new BookingService(
			$this->bookingMapper,
			$this->createMock(TripMapper::class),
			$this->updateMapper,
			$this->updateService,
			new BookingMatcher(),
			$this->db,
			$time,
		);
	}

	/**
	 * @param Booking[] $candidates
	 */
	private function candidates(array $candidates): void {
		$this->bookingMapper->method('findMatchCandidates')->willReturn($candidates);
	}

	private function extracted(string $status = 'confirmed'): ExtractedBooking {
		return new ExtractedBooking(
			'flight',
			'KLM',
			'YGUE6T',
			'29276863',
			$status,
			'AMS → SOU',
			['segments' => [['departureLocal' => '2026-07-25T08:35:00']]],
			'2026-07-25T08:35:00',
			'2026-07-25T10:00:00',
			0.9,
		);
	}

	private function existing(): Booking {
		$booking = new Booking();
		$booking->setId(12);
		$booking->setUserId('alice');
		$booking->setType('flight');
		$booking->setProvider('KLM');
		$booking->setBookingReference('YGUE6T');
		$booking->setConfirmationNumber('29276863');
		$booking->setDetails('{"segments":[{"departureLocal":"2026-07-25T08:35:00"}]}');
		$booking->setStartDate(new \DateTime('2026-07-25T08:35:00'));
		$booking->setStatus(Booking::STATUS_ACTIVE);
		$booking->setReviewState(Booking::REVIEW_CONFIRMED);
		return $booking;
	}

	public function testFirstMessageCreatesADraftBooking(): void {
		$this->candidates([]);
		$this->bookingMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (Booking $b): bool => $b->getReviewState() === Booking::REVIEW_DRAFT
				&& $b->getStatus() === Booking::STATUS_ACTIVE
				&& $b->getBookingReference() === 'YGUE6T'
				&& $b->getSourceMessageId() === '<m1@example.com>'));
		$this->bookingMapper->expects($this->never())->method('update');

		$applied = $this->service->applyExtraction('alice', '<m1@example.com>', [$this->extracted()]);

		$this->assertSame(1, $applied->created);
		$this->assertSame([], $applied->related);
	}

	public function testTheModelsStringsAreFittedToTheirColumnsRatherThanLost(): void {
		// An over-long title is no reason to lose the booking, and failing the
		// insert used to fail the email on every retry. SQLite, which the suite's
		// CI mode uses, would not have refused it, so this is the only guard.
		$this->candidates([]);
		$long = new ExtractedBooking(
			'accommodation', str_repeat('P', 300), 'ABC12345', null, 'confirmed', str_repeat('T', 400),
			['checkIn' => ['local' => '2026-07-25T14:00:00']], '2026-07-25T14:00:00', null, 0.9,
		);
		$this->bookingMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (Booking $b): bool => mb_strlen((string)$b->getTitle()) === 255
				&& mb_strlen((string)$b->getProvider()) === 255
				&& $b->getBookingReference() === 'ABC12345'));

		$this->assertSame(1, $this->service->applyExtraction('alice', '<m1@example.com>', [$long])->created);
	}

	public function testAnOverLongEditIsRefusedNotCut(): void {
		// What the user typed is refused: cutting it would save something they
		// did not enter.
		$this->bookingMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->service->updateBookingFields('alice', 12, ['title' => str_repeat('a', 256)]);
	}

	public function testAnOverLongTripNameIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->createTrip('alice', str_repeat('a', 256));
	}

	public function testRenamingATripToAnOverLongNameIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->updateTrip('alice', 7, ['name' => str_repeat('a', 256)]);
	}

	public function testWhatAnEmailSaysAboutOneBookingIsProposedTogether(): void {
		$this->candidates([$this->existing()]);
		$this->proposed = new ProposedUpdates(1, ['a note']);
		$this->updateService->expects($this->once())->method('withdraw')->with('alice', '<m@example.com>');
		$this->updateService->expects($this->once())->method('propose')
			->with('alice', '<m@example.com>', $this->callback(static fn (array $said): bool => array_keys($said) === [12]
				&& array_map(static fn (ExtractedUpdate $u): string => $u->status, $said[12]) === ['changed', 'cancelled']))
			->willReturnCallback(fn (): ProposedUpdates => $this->proposed);

		$applied = $this->service->applyExtraction('alice', '<m@example.com>', [$this->extracted('changed')], [$this->undated('cancelled')]);

		$this->assertSame(1, $applied->proposed->count);
		$this->assertSame(['a note'], $applied->proposed->notes);
	}

	public function testSecondMessageForTheSameBookingIsReportedNotApplied(): void {
		$this->candidates([$this->existing()]);
		// The whole point: an existing booking is never written to.
		$this->bookingMapper->expects($this->never())->method('update');
		$this->bookingMapper->expects($this->never())->method('insert');

		$applied = $this->service->applyExtraction('alice', '<m2@example.com>', [$this->extracted()]);

		$this->assertSame(0, $applied->created);
		$this->assertCount(1, $applied->related);
		$this->assertStringContainsString('#12', $applied->related[0]->description);
		$this->assertTrue($applied->related[0]->suppressed);
		$this->assertSame(BookingMatch::REASON_IDENTIFIER, $applied->related[0]->reason);
		// The id, not only the sentence: this is what lets the Messages view
		// offer to open the booking rather than merely name it.
		$this->assertSame([12], $applied->relatedBookingIds());
	}

	public function testACancellationInAFirstMessageStillCreatesACancelledBooking(): void {
		$this->candidates([]);
		$this->bookingMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (Booking $b): bool => $b->getStatus() === Booking::STATUS_CANCELLED
				&& $b->getReviewState() === Booking::REVIEW_DRAFT));

		$this->assertSame(1, $this->service->applyExtraction('alice', '<m4@example.com>', [$this->extracted('cancelled')])->created);
	}

	public function testABookingWithEveryLegCancelledIsCreatedAsCancelled(): void {
		$this->candidates([]);
		$leg = ['departureLocal' => '2027-03-14T10:05:00'];
		$statuses = [];
		$this->bookingMapper->expects($this->exactly(2))->method('insert')
			->with($this->callback(static function (Booking $b) use (&$statuses): bool {
				$statuses[] = $b->getStatus();
				return true;
			}));
		foreach ([[['cancelled' => true] + $leg, ['cancelled' => true] + $leg], [['cancelled' => true] + $leg, $leg]] as $legs) {
			$this->service->applyExtraction('alice', '<m@example.com>', [
				new ExtractedBooking('flight', 'KLM', 'K7QX2M', null, 'changed', null, ['segments' => $legs], '2027-03-14T10:05:00'),
			]);
		}

		$this->assertSame([Booking::STATUS_CANCELLED, Booking::STATUS_ACTIVE], $statuses);
	}

	private function undated(string $status, ?string $reference = 'YGUE6T'): UndatedBooking {
		return new UndatedBooking(
			new ExtractedBooking('flight', null, $reference, null, $status, null, ['segments' => []]),
			new ExtractionIssue(ExtractionIssue::REASON_MISSING_DEPARTURE, 'no dates', true),
		);
	}

	public function testAnUndatedBookingIsMatchedByItsReferenceAndNeverStored(): void {
		$this->bookingMapper->method('findIdentifiers')->willReturn([12 => ['YGUE6T', '29276863']]);
		$this->bookingMapper->expects($this->once())->method('findMatchCandidates')
			->with('alice', 'flight', null, $this->anything(), [12])
			->willReturn([$this->existing()]);
		$this->bookingMapper->expects($this->never())->method('insert');

		$applied = $this->service->applyExtraction('alice', '<m@example.com>', [], [$this->undated('cancelled')]);

		$this->assertSame([12], $applied->relatedBookingIds());
		$this->assertSame([], $applied->issues);
		$this->assertSame([], $applied->unmatched);
	}

	public function testAnUndatedFollowUpThatMatchesNothingNamesItsReference(): void {
		$this->candidates([]);
		$this->bookingMapper->expects($this->never())->method('insert');

		foreach (['cancelled' => 'cancels', 'changed' => 'changes'] as $status => $verb) {
			$applied = $this->service->applyExtraction('alice', '<m@example.com>', [], [$this->undated($status)]);

			$this->assertSame(['This email ' . $verb . ' a booking with reference YGUE6T, and you have none with it.'], $applied->unmatched);
			$this->assertSame([], $applied->issues);
			$this->assertSame([], $applied->related);
		}
	}

	public function testAnUndatedFollowUpThatOnlyMayMatchCreatesAndFlagsNothing(): void {
		// Each has an identifier the other lacks: as likely two bookings of one order.
		$this->candidates([$this->existing()]);
		$this->bookingMapper->expects($this->never())->method('insert');
		$this->bookingMapper->expects($this->never())->method('setDuplicateGroup');
		$undated = new UndatedBooking(
			new ExtractedBooking('flight', null, 'YGUE6T', 'OTHER123', 'changed', null, []),
			$this->undated('changed')->issue,
		);

		$applied = $this->service->applyExtraction('alice', '<m@example.com>', [], [$undated]);

		$this->assertSame([], $applied->related);
		$this->assertStringContainsString('may be booking #12, but it is not certain', $applied->unmatched[0]);
	}

	public function testAnUndatedConfirmationThatMatchesNothingIsALoss(): void {
		$this->candidates([]);
		$undated = $this->undated('confirmed');

		$applied = $this->service->applyExtraction('alice', '<m@example.com>', [], [$undated]);

		$this->assertSame([$undated->issue], $applied->issues);
		$this->assertSame([], $applied->unmatched);
	}

	public function testMixedResultsAreCountedSeparately(): void {
		$hotel = new ExtractedBooking(
			'accommodation',
			'Booking.com',
			'HOTEL-1',
			null,
			'confirmed',
			'Hotel Sol',
			['checkIn' => ['local' => '2026-07-25T15:00:00']],
			'2026-07-25T15:00:00',
			'2026-07-28T11:00:00',
			null,
		);
		// The flight already exists; the hotel does not.
		$this->bookingMapper->method('findMatchCandidates')->willReturnCallback(
			fn (string $u, string $type): array => $type === 'flight' ? [$this->existing()] : [],
		);
		$this->bookingMapper->expects($this->once())->method('insert');

		$applied = $this->service->applyExtraction('alice', '<m5@example.com>', [$this->extracted(), $hotel]);

		$this->assertSame(1, $applied->created);
		$this->assertCount(1, $applied->related);
	}

	/**
	 * Observed: an outward and a return in one email shared their order number,
	 * and the return was matched against the outward written a moment earlier
	 * in the same call — suppressed as a "second email" about it.
	 */
	public function testBookingsFromOneExtractionAreNeverMatchedAgainstEachOther(): void {
		$outward = new ExtractedBooking('bus', 'Voyages Léonard', '37713299', '27874980', 'confirmed', 'Ghent to Charleroi Airport',
			['segments' => [['departureLocal' => '2026-11-06T11:00:00']]], '2026-11-06T11:00:00', null, null);
		$return = new ExtractedBooking('bus', 'Voyages Léonard', '37713299', '27874980', 'confirmed', 'Charleroi Airport to Ghent',
			['segments' => [['departureLocal' => '2026-11-11T15:00:00']]], '2026-11-11T15:00:00', null, null);

		// The mapper behaves as the database would: what was inserted is a
		// candidate for the next lookup. Identical identifiers on purpose — even
		// then, the model's own split stands.
		$stored = [];
		$this->bookingMapper->expects($this->exactly(2))->method('insert')
			->with($this->callback(static function (Booking $b) use (&$stored): bool {
				$stored[] = $b;
				return true;
			}));
		$this->bookingMapper->method('findMatchCandidates')->willReturnCallback(static function () use (&$stored): array {
			return $stored;
		});

		$applied = $this->service->applyExtraction('alice', '<flibco@example.com>', [$outward, $return]);

		$this->assertSame(2, $applied->created);
		$this->assertSame([], $applied->related);
	}

	/**
	 * Review item 14: the identifier lookup compared the stored column with
	 * `IN`, so a rebooking whose dates left the ±14-day window was found only
	 * if the model wrote its reference exactly as before.
	 */
	public function testARebookingOutsideTheWindowIsFoundThoughItsReferenceIsWrittenDifferently(): void {
		$stored = $this->existing();
		$stored->setBookingReference('ES867-772 590');
		$stored->setConfirmationNumber(null);
		$this->bookingMapper->method('findIdentifiers')->with('alice', 'flight')
			->willReturn([12 => ['ES867-772 590', null], 13 => ['ZZZZZZZ', null]]);
		// The window around 2026-10-01 does not reach the July booking, so only
		// the identifier hit can bring it in.
		$this->bookingMapper->expects($this->once())->method('findMatchCandidates')
			->with('alice', 'flight', $this->anything(), $this->anything(), [12])
			->willReturn([$stored]);
		$this->bookingMapper->expects($this->never())->method('insert');

		$rebooked = new ExtractedBooking('flight', 'KLM', 'es867772590', null, 'confirmed', 'AMS → SOU',
			['segments' => [['departureLocal' => '2026-10-01T08:35:00']]], '2026-10-01T08:35:00', null, 0.9);
		$applied = $this->service->applyExtraction('alice', '<m9@example.com>', [$rebooked]);

		$this->assertSame(0, $applied->created);
		$this->assertSame(12, $applied->related[0]->bookingId);
	}

	public function testWithoutAUsableIdentifierOnlyTheDateWindowIsAsked(): void {
		// "N/A" normalises to nothing, so no stored identifier can be evidence.
		$this->bookingMapper->expects($this->never())->method('findIdentifiers');
		$this->bookingMapper->expects($this->once())->method('findMatchCandidates')
			->with('alice', 'flight', $this->anything(), $this->anything(), [])
			->willReturn([]);

		$this->service->applyExtraction('alice', '<m10@example.com>', [new ExtractedBooking('flight', 'KLM', 'N/A', null, 'confirmed', 'AMS → SOU',
			['segments' => [['departureLocal' => '2026-07-25T08:35:00']]], '2026-07-25T08:35:00', null, 0.9)]);
	}

	public function testAPossibleDuplicateIsStoredAndFlaggedRatherThanDropped(): void {
		// Same airline, same day, but the two references disagree — evidence
		// both ways. Suppressing would be the one irreversible mistake here.
		$other = $this->existing();
		$other->setBookingReference('ZZZZZZ');
		$other->setConfirmationNumber(null);
		$this->candidates([$other]);
		// The resemblance is recorded on the bookings, which is what it is about
		// — not on the message, which is only where it was noticed. The group is
		// named after the older booking, and the older booking joins it too.
		$this->bookingMapper->expects($this->once())
			->method('setDuplicateGroup')
			->with('alice', 12, 12);
		$this->bookingMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (Booking $b): bool => $b->getDuplicateGroupId() === 12));

		$applied = $this->service->applyExtraction('alice', '<m6@example.com>', [$this->extracted()]);

		$this->assertSame(1, $applied->created);
		$this->assertCount(1, $applied->related);
		$this->assertFalse($applied->related[0]->suppressed);
		$this->assertSame(BookingMatch::REASON_POSSIBLE, $applied->related[0]->reason);
		$this->assertStringContainsString('may duplicate', $applied->related[0]->description);
		// messages.related_booking_ids means only "this email is about bookings
		// that already existed". A possible duplicate is not that.
		$this->assertSame([], $applied->relatedBookingIds());
	}

	public function testASuppressedMatchLeavesNoDuplicateFlagBehind(): void {
		// Nothing was written, so there is no second booking to compare against.
		$this->candidates([$this->existing()]);
		$this->bookingMapper->expects($this->never())->method('insert');

		$applied = $this->service->applyExtraction('alice', '<m8@example.com>', [$this->extracted()]);

		$this->assertSame([12], $applied->relatedBookingIds());
	}

	public function testAThirdBookingJoinsTheGroupTheOthersAreAlreadyIn(): void {
		// Rather than starting a rival pair: three emails about one booking is
		// ordinary, and every member has to see every other one.
		$other = $this->existing();
		$other->setBookingReference('ZZZZZZ');
		$other->setConfirmationNumber(null);
		$other->setDuplicateGroupId(7);
		$this->candidates([$other]);
		// The group already has a name, so nothing is written to the existing row.
		$this->bookingMapper->expects($this->never())->method('setDuplicateGroup');
		$this->bookingMapper->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (Booking $b): bool => $b->getDuplicateGroupId() === 7));

		$this->service->applyExtraction('alice', '<m9@example.com>', [$this->extracted()]);
	}

	public function testLeavingAGroupOfThreeKeepsTheOtherTwoGrouped(): void {
		// Saying one booking is different settles nothing about the other two.
		$booking = $this->existing();
		$booking->setDuplicateGroupId(7);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->method('duplicateGroupMemberIds')->willReturn([13, 14]);
		$this->bookingMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (Booking $b): bool => $b->getDuplicateGroupId() === null))
			->willReturn($booking);
		$this->bookingMapper->expects($this->never())->method('clearDuplicateGroupOf');

		$this->service->leaveDuplicateGroup('alice', 12);
	}

	public function testAGroupWithOneMemberLeftIsDissolved(): void {
		// A group of one claims nothing; leaving the value behind would read like
		// a flag in the database and show as nothing in the UI.
		$booking = $this->existing();
		$booking->setDuplicateGroupId(7);
		$this->bookingMapper->method('find')->willReturn($booking);
		// The second count, after the commit, finds the group already gone.
		$this->bookingMapper->method('duplicateGroupMemberIds')->willReturnOnConsecutiveCalls([13], []);
		$this->bookingMapper->method('update')->willReturn($booking);
		// By id, not by group: a booking that joined meanwhile keeps its flag.
		$this->bookingMapper->expects($this->once())
			->method('clearDuplicateGroupOf')
			->with('alice', 13, 7);

		$this->service->leaveDuplicateGroup('alice', 12);
	}

	public function testLeavingAGroupIsOneTransaction(): void {
		// No crash can separate the member leaving from the group of one it
		// leaves behind being dissolved.
		$booking = $this->existing();
		$booking->setDuplicateGroupId(7);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->method('duplicateGroupMemberIds')->willReturn([13]);
		$order = [];
		$this->db->method('beginTransaction')->willReturnCallback(function () use (&$order): void {
			$order[] = 'begin';
		});
		$this->bookingMapper->method('update')->willReturnCallback(function (Booking $b) use (&$order): Booking {
			$order[] = 'update';
			return $b;
		});
		$this->bookingMapper->method('clearDuplicateGroupOf')->willReturnCallback(function () use (&$order): void {
			$order[] = 'clear';
		});
		$this->db->method('commit')->willReturnCallback(function () use (&$order): void {
			$order[] = 'commit';
		});

		$this->service->leaveDuplicateGroup('alice', 12);

		$this->assertSame(['begin', 'update', 'clear', 'commit'], array_slice($order, 0, 4));
	}

	public function testAGroupLeftByTwoAtOnceIsStillDissolvedAfterTheCommit(): void {
		// Inside its transaction each leaver still sees the other as a member,
		// so the count after the commit is the one that finds the last one alone.
		$booking = $this->existing();
		$booking->setDuplicateGroupId(7);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->method('update')->willReturn($booking);
		$this->bookingMapper->method('duplicateGroupMemberIds')->willReturnOnConsecutiveCalls([13, 14], [13]);
		$this->bookingMapper->expects($this->once())
			->method('clearDuplicateGroupOf')
			->with('alice', 13, 7);

		$this->service->leaveDuplicateGroup('alice', 12);
	}

	public function testDiscardingUnlinksTheBookingFromItsTrip(): void {
		// Discarding says the booking is wrong; a trip groups travel that is real.
		// Leaving it filed would keep a rejected booking feeding the trip's
		// derived dates and type lozenges.
		$booking = $this->existing();
		$booking->setTripId(3);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (Booking $b): bool => $b->getTripId() === null
				&& $b->getReviewState() === Booking::REVIEW_DISCARDED))
			->willReturn($booking);

		$this->service->setReviewState('alice', 12, Booking::REVIEW_DISCARDED);
	}

	public function testArchivingKeepsTheTripLink(): void {
		// Archiving says the travel happened and is done with, which is precisely
		// when it belongs to its trip — emptying past trips would destroy the
		// history the Trips view and the calendar are built on.
		$booking = $this->existing();
		$booking->setTripId(3);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (Booking $b): bool => $b->getTripId() === 3))
			->willReturn($booking);

		$this->service->setReviewState('alice', 12, Booking::REVIEW_ARCHIVED);
	}

	public function testOnlyAConfirmedBookingCanBeLinkedToATrip(): void {
		// A trip groups travel you have decided is real; a draft is an extraction
		// nobody has vouched for yet.
		$draft = $this->existing();
		$draft->setReviewState(Booking::REVIEW_DRAFT);
		$this->bookingMapper->method('find')->willReturn($draft);
		$this->bookingMapper->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->assignBookingToTrip('alice', 12, 3);
	}

	public function testUnlinkingIsAllowedFromAnyState(): void {
		// Otherwise a booking linked while confirmed and later restored to draft
		// would be stranded on the trip with no way out of it.
		$draft = $this->existing();
		$draft->setReviewState(Booking::REVIEW_DRAFT);
		$draft->setTripId(3);
		$this->bookingMapper->method('find')->willReturn($draft);
		$this->bookingMapper->expects($this->once())
			->method('update')
			->with($this->callback(static fn (Booking $b): bool => $b->getTripId() === null))
			->willReturn($draft);

		$this->service->assignBookingToTrip('alice', 12, null);
	}

	public function testPurgingTheLastComparableBookingDissolvesTheGroup(): void {
		$booking = $this->existing();
		$booking->setDuplicateGroupId(7);
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->method('duplicateGroupMemberIds')->willReturnOnConsecutiveCalls([13], []);
		$this->bookingMapper->expects($this->once())->method('delete');
		$this->bookingMapper->expects($this->once())
			->method('clearDuplicateGroupOf')
			->with('alice', 13, 7);
		$this->db->expects($this->once())->method('commit');

		$this->service->purge('alice', 12);
	}

	public function testDeletingABookingForGoodTakesItsUpdatesWithItInOneTransaction(): void {
		$steps = [];
		$this->bookingMapper->method('find')->with(12, 'alice')->willReturn($this->existing());
		$this->bookingMapper->method('delete')->willReturnCallback(static function (Booking $booking) use (&$steps): Booking {
			$steps[] = 'booking';
			return $booking;
		});
		$this->updateMapper->expects($this->once())->method('deleteForBooking')->with('alice', 12)
			->willReturnCallback(static function () use (&$steps): void {
				$steps[] = 'updates';
			});
		$this->db->method('commit')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'commit';
		});

		$this->service->purge('alice', 12);

		$this->assertSame(['booking', 'updates', 'commit'], $steps);
	}

	public function testAConfirmationNumberReusedAsAReferenceIsTheSameBooking(): void {
		// The observed miss, end to end: the second email calls the first
		// email\'s confirmation number its booking reference.
		$this->candidates([$this->existing()]);
		$this->bookingMapper->expects($this->never())->method('insert');

		$second = new ExtractedBooking(
			'flight',
			'KLM',
			'29276863',
			null,
			'confirmed',
			'AMS → SOU',
			['segments' => [['departureLocal' => '2026-07-25T08:35:00']]],
			'2026-07-25T08:35:00',
			null,
			null,
		);

		$applied = $this->service->applyExtraction('alice', '<m7@example.com>', [$second]);

		$this->assertSame(0, $applied->created);
		$this->assertSame([12], $applied->relatedBookingIds());
	}
}
