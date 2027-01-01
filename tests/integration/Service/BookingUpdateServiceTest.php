<?php

declare(strict_types=1);

namespace Integration\Service;

require_once __DIR__ . '/../Db/MapperTestCase.php';

use Integration\Db\MapperTestCase;
use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingUpdate;
use OCA\TravelManager\Exception\UpdateRefusedException;
use OCA\TravelManager\Service\BookingMatcher;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\BookingUpdateService;
use OCA\TravelManager\Service\Dto\AppliedExtraction;
use OCA\TravelManager\Service\Dto\AppliedUpdate;
use OCA\TravelManager\Service\Dto\BookingState;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\UpdateChange;
use OCA\TravelManager\Service\ExtractionService;
use OCA\TravelManager\Service\FieldAges;
use OCA\TravelManager\Service\UpdatePlanner;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Emails in, proposals out, and the user's decisions on them, against a real
 * database: what matters here is which rows are left and in what state.
 *
 * All names, references and ticket numbers are made up.
 */
final class BookingUpdateServiceTest extends MapperTestCase {
	private const ORIGINAL = '<original@example.com>';
	private const FIRST = '<first@example.com>';
	private const SECOND = '<second@example.com>';

	private BookingService $service;
	private BookingUpdateService $updateService;

	protected function setUp(): void {
		parent::setUp();
		$db = \OCP\Server::get(IDBConnection::class);
		// One and the same second throughout, as a quick user would have it.
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime('2027-04-01 12:00:00'));
		$this->updateService = new BookingUpdateService(
			$this->bookings, $this->updates, $this->messages, new UpdatePlanner(new BookingMatcher()), new ExtractionService(), $db, $time,
		);
		$this->service = new BookingService($this->bookings, $this->trips, $this->updates, $this->updateService, new BookingMatcher(), $db, $time);

		$this->message(['messageId' => self::ORIGINAL, 'sentAt' => '2027-02-01 10:00:00', 'bodyText' => 'Hello']);
		$this->message(['messageId' => self::FIRST, 'sentAt' => '2027-03-01 10:00:00', 'bodyText' => 'Hello']);
		$this->message(['messageId' => self::SECOND, 'sentAt' => '2027-03-03 10:00:00', 'bodyText' => 'Hello']);
	}

	/* ---------------------------------------------------------------- helpers */

	/**
	 * What the model made of an email, all the way through the parser.
	 *
	 * @param array<string, mixed> $booking
	 */
	private function read(string $messageId, array $booking, string $user = self::USER): AppliedExtraction {
		$result = (new ExtractionService())->parseAndValidate(json_encode(['bookings' => [$booking + [
			'type' => 'flight', 'booking_reference' => 'K7QX2M', 'status' => 'changed', 'details' => [],
		]]], JSON_THROW_ON_ERROR));
		return $this->service->applyExtraction($user, $messageId, $result->bookings, $result->undated);
	}

	/**
	 * @param array<string, mixed> $more
	 * @return array<string, mixed>
	 */
	private static function leg(string $departure, array $more = []): array {
		return $more + ['flightNumber' => 'SK123', 'origin' => 'OSL', 'destination' => 'BRU', 'departureLocal' => $departure];
	}

	/**
	 * @param array<string, mixed> ...$legs
	 * @return array<string, mixed>
	 */
	private static function legs(array ...$legs): array {
		return ['details' => ['segments' => $legs]];
	}

	private function original(): int {
		$this->assertSame(1, $this->read(self::ORIGINAL, ['status' => 'confirmed'] + self::legs(self::leg('2027-05-25T10:00:00')))->created);
		return $this->bookings->findAllOldestFirst(self::USER)[0]->getId();
	}

	/** The one update an email left, or null. */
	private function row(string $messageId): ?BookingUpdate {
		$rows = array_values(array_filter(
			$this->updates->findAllOldestFirst(self::USER),
			static fn (BookingUpdate $u): bool => $u->getSourceMessageId() === $messageId,
		));
		$this->assertLessThan(2, count($rows));
		return $rows[0] ?? null;
	}

	private function id(string $messageId): int {
		return $this->row($messageId)?->getId() ?? self::fail('No update for ' . $messageId);
	}

	private function assertState(string $messageId, string $state, ?string $reason = null): void {
		$row = $this->row($messageId);
		$this->assertSame([$state, $reason], [$row?->getState(), $row?->getReason()]);
		$this->assertSame($state === 'pending', $row?->getDecidedAt() === null);
		$this->assertSame($state !== 'applied', $row?->getChanges() === null);
	}

	/** The token the card would show: planned here as the read side will. */
	private function token(string $messageId): string {
		$row = $this->row($messageId);
		$this->assertNotNull($row);
		$booking = $this->bookings->find($row->getBookingId(), self::USER);
		$entries = array_map(ExtractedUpdate::fromJson(...), json_decode($row->getExtracted(), true));
		$applied = [];
		foreach ($this->updates->findForBooking(self::USER, $row->getBookingId()) as $other) {
			if ($other->getState() === 'applied') {
				$applied[] = new AppliedUpdate((string)$other->getSentAt()?->format('Y-m-d\TH:i:s'), array_values(array_filter(array_map(UpdateChange::fromJson(...), json_decode((string)$other->getChanges(), true)))));
			}
		}
		return (new UpdatePlanner(new BookingMatcher()))->plan(
			new BookingState($booking->getType(), $booking->getStatus(), $booking->getProvider(), $booking->getBookingReference(), $booking->getConfirmationNumber(), $booking->decodedDetails()),
			$entries,
			$row->getSentAt()?->format('Y-m-d\TH:i:s'),
			new FieldAges('2027-02-01T10:00:00', $applied),
		)->token;
	}

	private function apply(string $messageId): Booking {
		return $this->updateService->apply(self::USER, $this->id($messageId), $this->token($messageId));
	}

	private static function departure(Booking $booking): string {
		return $booking->decodedDetails()['segments'][0]['departureLocal'];
	}

	private function assertRefused(\Closure $action, string $message): void {
		try {
			$action();
		} catch (UpdateRefusedException $e) {
			$this->assertStringContainsString($message, $e->getMessage());
			return;
		}
		self::fail('Not refused');
	}

	/* --------------------------------------------------------------- proposing */

	public function testALaterEmailProposesAndChangesNothing(): void {
		$id = $this->original();
		$before = $this->bookings->find($id, self::USER)->jsonSerialize();

		$applied = $this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:40:00')));

		$this->assertSame([0, 1], [$applied->created, $applied->proposed->count]);
		$this->assertSame([$id], $applied->relatedBookingIds());
		$this->assertState(self::FIRST, 'pending');
		$this->assertSame('2027-03-01 10:00:00', $this->row(self::FIRST)?->getSentAt()?->format('Y-m-d H:i:s'));
		$this->assertSame($before, $this->bookings->find($id, self::USER)->jsonSerialize());
	}

	public function testAnEmailWithNothingNewLeavesNoRow(): void {
		$this->original();

		$reminder = $this->read(self::FIRST, ['status' => 'confirmed'] + self::legs(self::leg('2027-05-25T10:00:00')));
		$this->assertSame(0, $reminder->proposed->count);
		$this->assertSame([], $reminder->proposed->notes);

		// It says something changed, and we do not see what: worth a word.
		$changed = $this->read(self::SECOND, self::legs(self::leg('2027-05-25T10:00:00')));
		$this->assertSame(0, $changed->proposed->count);
		$this->assertStringContainsString('could not find', $changed->proposed->notes[0]);
		$this->assertSame(0, $this->updates->countForUser(self::USER));
	}

	public function testARetryReplacesAProposalAndAsksAgainAboutARejectedOne(): void {
		$id = $this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:40:00')));
		$first = $this->id(self::FIRST);

		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:50:00')));
		$this->assertNotSame($first, $this->id(self::FIRST));
		$this->assertStringContainsString('11:50', (string)$this->row(self::FIRST)?->getExtracted());

		$this->updateService->reject(self::USER, $this->id(self::FIRST));
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:50:00')));
		$this->assertState(self::FIRST, 'pending');

		$this->apply(self::FIRST);
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:50:00')));
		$this->assertState(self::FIRST, 'applied');
		$this->assertSame('2027-05-25T11:50:00', self::departure($this->bookings->find($id, self::USER)));
	}

	public function testAFollowUpReadBeforeItsOriginalProposesOnARetry(): void {
		$cancellation = ['status' => 'cancelled'];
		$this->assertCount(1, $this->read(self::FIRST, $cancellation)->unmatched);
		$this->assertSame(0, $this->updates->countForUser(self::USER));

		$this->original();
		$this->assertSame(1, $this->read(self::FIRST, $cancellation)->proposed->count);

		$booking = $this->apply(self::FIRST);
		$this->assertSame(Booking::STATUS_CANCELLED, $booking->getStatus());
		$this->assertSame('2027-05-25', $booking->getStartDate()?->format('Y-m-d'), 'a cancelled booking keeps its dates');
	}

	public function testUsersDoNotReachEachOther(): void {
		$this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:40:00')));

		// The same email at someone else's: a booking of their own, no proposal.
		$this->assertSame(1, $this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:40:00')), self::OTHER)->created);
		$this->assertSame(0, $this->updates->countForUser(self::OTHER));
		$this->assertState(self::FIRST, 'pending');
		foreach (['reject', 'reopen', 'undo'] as $action) {
			try {
				$this->updateService->$action(self::OTHER, $this->id(self::FIRST));
				self::fail($action . ' reached another user\'s update');
			} catch (DoesNotExistException) {
				$this->assertState(self::FIRST, 'pending');
			}
		}
	}

	/* ---------------------------------------------------------------- deciding */

	public function testApplyingAndUndoing(): void {
		$id = $this->original();
		$before = $this->bookings->find($id, self::USER);
		$this->read(self::FIRST, self::legs(
			['flightNumber' => 'SK459', 'origin' => 'OSL', 'destination' => 'CPH', 'departureLocal' => '2027-05-26T08:00:00', 'arrivalLocal' => '2027-05-26T09:00:00'],
			['flightNumber' => 'SK1761', 'origin' => 'CPH', 'destination' => 'BRU', 'departureLocal' => '2027-05-26T11:00:00', 'arrivalLocal' => '2027-05-26T12:30:00'],
		));

		$after = $this->apply(self::FIRST);

		$this->assertState(self::FIRST, 'applied');
		$this->assertCount(2, $after->decodedDetails()['segments']);
		$this->assertSame('2027-05-26 08:00 - 2027-05-26 12:30', $after->getStartDate()?->format('Y-m-d H:i') . ' - ' . $after->getEndDate()?->format('Y-m-d H:i'));
		$this->assertSame(Booking::REVIEW_DRAFT, $after->getReviewState(), 'a draft stays a draft');
		$this->assertSame(self::ORIGINAL, $after->getSourceMessageId());

		$undone = $this->updateService->undo(self::USER, $this->id(self::FIRST));

		$this->assertState(self::FIRST, 'pending');
		$this->assertSame('2027-05-25T10:00:00', self::departure($undone));
		$this->assertEquals([$before->getStartDate(), $before->getEndDate()], [$undone->getStartDate(), $undone->getEndDate()]);
	}

	public function testOnlyWhatWasShownIsApplied(): void {
		$id = $this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:40:00')));
		$update = $this->id(self::FIRST);
		$token = $this->token(self::FIRST);

		$this->assertRefused(fn () => $this->updateService->apply(self::USER, $update, 'something else'), 'no longer what you were shown');
		$this->assertState(self::FIRST, 'pending');
		$this->assertSame('2027-05-25T10:00:00', self::departure($this->bookings->find($id, self::USER)));

		$this->updateService->apply(self::USER, $update, $token);
		$this->assertRefused(fn () => $this->updateService->apply(self::USER, $update, $token), 'in the meantime');
		$this->assertRefused(fn () => $this->updateService->reject(self::USER, $update), 'in the meantime');
	}

	public function testUndoGoesBackOneUpdateAtATime(): void {
		$this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));
		$this->read(self::SECOND, self::legs(self::leg('2027-05-25T12:00:00')));
		// The later row first, in the same second: only the order of applying counts.
		$this->updateService->reject(self::USER, $this->id(self::SECOND));
		$this->apply(self::FIRST);
		$this->updateService->reopen(self::USER, $this->id(self::SECOND));
		$this->apply(self::SECOND);

		$this->assertRefused(fn () => $this->updateService->undo(self::USER, $this->id(self::FIRST)), 'Undo the newer one first');
		$this->assertSame('2027-05-25T11:00:00', self::departure($this->updateService->undo(self::USER, $this->id(self::SECOND))));
		$this->assertSame('2027-05-25T10:00:00', self::departure($this->updateService->undo(self::USER, $this->id(self::FIRST))));
	}

	public function testTheOrderOfApplyingCountsNotThatOfTheRows(): void {
		$this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T10:00:00', ['seat' => '21A'])));
		$this->read(self::SECOND, self::legs(self::leg('2027-05-25T12:00:00')));
		$this->apply(self::SECOND);
		$this->apply(self::FIRST);

		// The row made first was applied last, in what is the same second.
		$this->assertRefused(fn () => $this->updateService->undo(self::USER, $this->id(self::SECOND)), 'Undo the newer one first');
		$this->updateService->undo(self::USER, $this->id(self::FIRST));
		$this->assertSame('2027-05-25T10:00:00', self::departure($this->updateService->undo(self::USER, $this->id(self::SECOND))));
	}

	public function testAnUpdateClosesWhenANewerOneSettlesItAndOpensAgain(): void {
		$this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));
		$this->read(self::SECOND, self::legs(self::leg('2027-05-25T12:00:00')));

		$this->apply(self::SECOND);
		$this->assertState(self::FIRST, 'rejected', 'replaced');
		$this->assertRefused(fn () => $this->updateService->reopen(self::USER, $this->id(self::FIRST)), 'nothing left to change');

		$this->updateService->undo(self::USER, $this->id(self::SECOND));
		$this->assertState(self::FIRST, 'pending');

		// What the user rejected stays so, whatever becomes of the others.
		$this->updateService->reject(self::USER, $this->id(self::FIRST));
		$this->apply(self::SECOND);
		$this->updateService->undo(self::USER, $this->id(self::SECOND));
		$this->assertState(self::FIRST, 'rejected');
	}

	public function testAnUpdateOlderThanWhatIsAppliedClosesAtOnce(): void {
		$this->original();
		$this->read(self::SECOND, self::legs(self::leg('2027-05-25T12:00:00')));
		$this->apply(self::SECOND);

		$this->assertSame(1, $this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')))->proposed->count);
		$this->assertState(self::FIRST, 'rejected', 'replaced');
	}

	public function testForwardedEmailsGoByWhenTheyWereWritten(): void {
		// Forwarded in the wrong order, months later: the newer one first.
		$forwarded = static fn (string $id, string $written, string $arrived): array => [
			'messageId' => $id, 'subject' => 'Fw: Your booking', 'sentAt' => $arrived,
			'bodyText' => "From: Airline <a@example.com>\nSent: $written\nTo: Ola\nSubject: Your booking\n\nHello",
		];
		$this->message($forwarded('<new@example.com>', '3 March 2027 09:00', '2027-06-01 10:00:00'));
		$this->message($forwarded('<old@example.com>', '1 March 2027 09:00', '2027-06-01 10:05:00'));
		$this->original();
		$this->read('<new@example.com>', self::legs(self::leg('2027-05-25T12:00:00')));
		$this->assertSame('2027-03-03 09:00', $this->row('<new@example.com>')?->getSentAt()?->format('Y-m-d H:i'));
		$this->apply('<new@example.com>');

		$this->read('<old@example.com>', self::legs(self::leg('2027-05-25T11:00:00')));

		$this->assertState('<old@example.com>', 'rejected', 'replaced');
	}

	public function testABookingWhoseEmailLostItsTextStillTakesUpdates(): void {
		// As after importing a backup without email text: the original arrived late,
		// and whether it was a forwarded one can no longer be told.
		$this->message(['messageId' => '<late@example.com>', 'sentAt' => '2027-06-01 10:00:00', 'bodyText' => null]);
		$this->read('<late@example.com>', ['status' => 'confirmed'] + self::legs(self::leg('2027-05-25T10:00:00')));

		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));

		$this->assertState(self::FIRST, 'pending');
	}

	public function testReopeningARejectedUpdateFindsOutWhetherItStillSaysAnything(): void {
		$this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));
		$this->read(self::SECOND, self::legs(self::leg('2027-05-25T11:00:00')));
		$this->updateService->reject(self::USER, $this->id(self::SECOND));
		$this->apply(self::FIRST);

		$this->updateService->reopen(self::USER, $this->id(self::SECOND));

		$this->assertState(self::SECOND, 'rejected', 'nothing_new');
	}

	public function testAnEditThatSaysTheSameClosesAnUpdate(): void {
		$id = $this->original();
		$this->read(self::FIRST, ['confirmation_number' => 'ZZ998877', 'status' => 'confirmed'] + self::legs(self::leg('2027-05-25T10:00:00')));
		$this->assertState(self::FIRST, 'pending');

		$edited = $this->service->updateBookingFields(self::USER, $id, ['confirmationNumber' => 'zz-998877']);

		$this->assertSame('zz-998877', $edited->getConfirmationNumber());
		$this->assertState(self::FIRST, 'rejected', 'nothing_new');
	}

	public function testAnEditAfterwardsStandsInTheWayOfUndo(): void {
		$id = $this->original();
		$this->read(self::FIRST, ['confirmation_number' => 'ZZ998877'] + self::legs(self::leg('2027-05-25T11:00:00')));
		$this->apply(self::FIRST);
		$this->service->updateBookingFields(self::USER, $id, ['confirmationNumber' => 'MINE1234']);

		$this->assertRefused(fn () => $this->updateService->undo(self::USER, $this->id(self::FIRST)), 'cannot be undone');
		$this->assertState(self::FIRST, 'applied');
		$this->assertSame('2027-05-25T11:00:00', self::departure($this->bookings->find($id, self::USER)));
	}

	public function testABookingThatIsPutAwayTakesNoDecisions(): void {
		$id = $this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));
		$token = $this->token(self::FIRST);

		foreach ([Booking::REVIEW_DISCARDED, Booking::REVIEW_ARCHIVED] as $state) {
			$this->service->setReviewState(self::USER, $id, $state);
			$this->assertRefused(fn () => $this->updateService->apply(self::USER, $this->id(self::FIRST), $token), 'Restore it first');
			$this->assertRefused(fn () => $this->updateService->reject(self::USER, $this->id(self::FIRST)), 'Restore it first');
			$this->assertState(self::FIRST, 'pending');
		}

		$this->service->setReviewState(self::USER, $id, Booking::REVIEW_CONFIRMED);
		$this->assertSame(Booking::REVIEW_CONFIRMED, $this->updateService->apply(self::USER, $this->id(self::FIRST), $token)->getReviewState());
	}

	public function testDeletingABookingTakesItsUpdatesWithIt(): void {
		$id = $this->original();
		$this->read(self::FIRST, self::legs(self::leg('2027-05-25T11:00:00')));

		$this->service->purge(self::USER, $id);

		$this->assertSame(0, $this->updates->countForUser(self::USER));
	}
}
