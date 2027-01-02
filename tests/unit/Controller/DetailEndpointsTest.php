<?php

declare(strict_types=1);

namespace Controller;

use OCA\TravelManager\Controller\BookingController;
use OCA\TravelManager\Controller\MessageController;
use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Db\TripMapper;
use OCA\TravelManager\Service\BookingMatcher;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\BookingUpdateService;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\MessageSummary;
use OCA\TravelManager\Service\IngestionService;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Which columns travel where: the bulky ones only with a single record, never
 * with a list.
 */
final class DetailEndpointsTest extends TestCase {
	private BookingMapper&MockObject $bookingMapper;
	private ProcessedMessageMapper&MockObject $messageMapper;
	private BookingUpdateService&MockObject $updateService;
	private IngestionService&MockObject $ingestionService;
	private BookingController $bookings;
	private MessageController $messages;

	protected function setUp(): void {
		parent::setUp();
		$this->bookingMapper = $this->createMock(BookingMapper::class);
		$this->messageMapper = $this->createMock(ProcessedMessageMapper::class);
		$this->updateService = $this->createMock(BookingUpdateService::class);
		$this->ingestionService = $this->createMock(IngestionService::class);
		$service = new BookingService(
			$this->bookingMapper,
			$this->createMock(TripMapper::class),
			$this->createMock(BookingUpdateMapper::class),
			$this->updateService,
			new BookingMatcher(),
			$this->createMock(IDBConnection::class),
			$this->createMock(ITimeFactory::class),
		);
		$request = $this->createMock(IRequest::class);
		$this->bookings = new BookingController('travelmanager', $request, $service, $this->messageMapper, $this->updateService, 'alice');
		$this->messages = new MessageController(
			'travelmanager',
			$request,
			$this->messageMapper,
			$this->ingestionService,
			$service,
			$this->updateService,
			'alice',
		);
	}

	private function booking(int $id, ?int $group = null, string $reviewState = Booking::REVIEW_DRAFT): Booking {
		$booking = new Booking();
		$booking->setId($id);
		$booking->setDetails('{"segments":[]}');
		$booking->setDuplicateGroupId($group);
		$booking->setReviewState($reviewState);
		return $booking;
	}

	private function message(): ProcessedMessage {
		$message = new ProcessedMessage();
		$message->setId(9);
		$message->setMessageId('<a@example.com>');
		$message->setLastResponse('{"bookings":[]}');
		$message->setRelatedBookingIds('4,5');
		return $message;
	}

	public function testBookingListIsAnEnvelopeOfSlimRows(): void {
		$this->bookingMapper->method('findPage')->willReturn([new BookingSummary($this->booking(1), true)]);
		$this->bookingMapper->method('countMatching')->willReturn(240);

		$data = $this->bookings->index(offset: 100, limit: 9999)->getData();
		self::assertSame([240, 100, 500], [$data['total'], $data['offset'], $data['limit']]);
		self::assertArrayNotHasKey('details', $data['items'][0]);
		self::assertTrue($data['items'][0]['hasPossibleDuplicate']);
	}

	public function testMessageListIsAnEnvelopeOfSlimRows(): void {
		$this->messageMapper->method('findPage')->willReturn([new MessageSummary($this->message(), false, true)]);
		$this->messageMapper->method('countMatching')->willReturn(1);

		$data = $this->messages->index()->getData();
		self::assertSame([1, 0, 100], [$data['total'], $data['offset'], $data['limit']]);
		self::assertArrayNotHasKey('lastResponse', $data['items'][0]);
		self::assertTrue($data['items'][0]['hasResponse']);
	}

	public function testTheOldFilterNamesStillWork(): void {
		$this->bookingMapper->expects(self::once())->method('findPage')
			->with('alice', self::callback(static fn ($query): bool => $query->filter === 'review'))
			->willReturn([]);
		$this->messageMapper->expects(self::once())->method('findPage')
			->with('alice', self::callback(static fn ($query): bool => $query->filter === 'attention'))
			->willReturn([]);
		$this->bookings->index(reviewState: 'review');
		$this->messages->index(status: 'attention');
	}

	public function testAnUnknownFilterIsABadRequest(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->bookings->index(filter: 'nope');
	}

	public function testLookingUpAMessageIdReturnsAtMostOneItem(): void {
		$this->messageMapper->method('findSummaryByMessageId')->willReturn(null);
		$data = $this->messages->index(messageId: '<gone@example.com>')->getData();
		self::assertSame([[], 0], [$data['items'], $data['total']]);
	}

	public function testABookingCarriesItsDetailsAndItsConnections(): void {
		$booking = $this->booking(1, 1);
		$booking->setSourceMessageId('<a@example.com>');
		$this->bookingMapper->method('find')->willReturn($booking);
		$this->bookingMapper->expects(self::once())->method('findLiveGroupMembers')
			->with('alice', [1], [1])
			->willReturn([new BookingSummary($this->booking(2, 1), true)]);
		$this->messageMapper->method('findSummaryByMessageId')
			->willReturn(new MessageSummary($this->message(), true, true));

		$this->updateService->expects(self::once())->method('updatesOf')->with($booking)->willReturn([['id' => 7]]);

		$data = $this->bookings->show(1)->getData();
		self::assertSame([['id' => 7]], $data['updates']);
		self::assertSame(['segments' => []], $data['booking']['details']);
		self::assertSame(9, $data['sourceMessage']['id'] ?? null);
		self::assertSame([2], array_column($data['duplicates'], 'id'));
		self::assertNull($data['trip']);
	}

	public function testABookingPutAwayIsComparedWithNothing(): void {
		$this->bookingMapper->method('find')->willReturn($this->booking(1, 1, Booking::REVIEW_DISCARDED));
		$this->bookingMapper->expects(self::once())->method('findLiveGroupMembers')->with('alice', [], [])->willReturn([]);
		self::assertSame([], $this->bookings->show(1)->getData()['duplicates']);
	}

	public function testAMessageCarriesItsResponseAndItsConnections(): void {
		$this->messageMapper->method('find')->willReturn($this->message());
		// Two of its bookings may be each other's duplicate, the third is alone
		// in its group and must not be reported as its own.
		$this->bookingMapper->method('findSummariesBySourceMessage')->willReturn([
			new BookingSummary($this->booking(1, 1), true),
			new BookingSummary($this->booking(2, 1), true),
			new BookingSummary($this->booking(3, 8), false),
		]);
		$this->bookingMapper->expects(self::once())->method('findSummariesByIds')->with('alice', [4, 5])
			->willReturn([new BookingSummary($this->booking(4), false)]);
		$this->bookingMapper->expects(self::once())->method('findLiveGroupMembers')->with('alice', [1, 8], [3])->willReturn([]);

		$this->updateService->expects(self::once())->method('updatesFrom')->willReturn([['id' => 7]]);

		$data = $this->messages->show(9)->getData();
		self::assertSame([['id' => 7]], $data['updates']);
		self::assertSame('{"bookings":[]}', $data['message']['lastResponse']);
		self::assertSame([1, 2, 3], array_column($data['createdBookings'], 'id'));
		self::assertSame([4], array_column($data['relatedBookings'], 'id'));
	}

	public function testRestoreClearsTheFlagAndTakesRejectionsBack(): void {
		$this->messageMapper->method('find')->willReturn($this->message());
		$this->updateService->expects(self::once())->method('reopenAllFrom')->with('alice', '<a@example.com>')->willReturn(true);
		$this->ingestionService->expects(self::once())->method('discardMessage')->with('alice', 9, false)->willReturn($this->message());

		self::assertSame(9, $this->messages->restore(9)->getData()['id']);
	}

	public function testRestoreSaysWhenNothingIsLeftToChange(): void {
		$this->messageMapper->method('find')->willReturn($this->message());
		$this->updateService->method('reopenAllFrom')->willReturn(false);
		$this->ingestionService->expects(self::never())->method('discardMessage');

		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('nothing left to change');
		$this->messages->restore(9);
	}

	public function testRestoreOfADiscardedMessageWorksWhateverItsUpdates(): void {
		$message = $this->message();
		$message->setDiscarded(true);
		$this->messageMapper->method('find')->willReturn($message);
		$this->updateService->method('reopenAllFrom')->willReturn(false);
		$this->ingestionService->expects(self::once())->method('discardMessage')->willReturn($message);

		$this->messages->restore(9);
	}
}
