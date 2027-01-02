<?php

declare(strict_types=1);

namespace OCA\TravelManager\Controller;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\BookingUpdateService;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\MessageSummary;
use OCA\TravelManager\Service\IngestionService;
use OCA\TravelManager\Service\ListQuery;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The ingestion ledger as a first-class view: what was read from the mailbox,
 * what became of it, and a way to re-run the ones that went wrong.
 *
 * @psalm-import-type TravelManagerMessage from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerMessageBody from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerMessageDetail from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerMessageList from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerBookingSummary from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class MessageController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ProcessedMessageMapper $mapper,
		private IngestionService $ingestionService,
		private BookingService $bookingService,
		private BookingUpdateService $updateService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the messages ingested for the current user, one page at a time
	 *
	 * @param string|null $filter Which messages: all (default), or one of five that share them out: waiting (queued or processing), attention (failed or dropped), bookings (processed or related), no_booking, discarded (also unmatched, and related ones whose every update was rejected)
	 * @param string|null $sort Order by received (default), processed, attempts, subject, sender or status
	 * @param string|null $direction asc or desc; dates and attempts default to desc, the rest to asc
	 * @param int $offset How many messages to skip
	 * @param int|null $limit Page size from 1 to 500; 100 by default
	 * @param string|null $messageId Return only the message with this RFC Message-ID, if the user has it
	 * @param string|null $status Deprecated alias of filter
	 * @param string|null $q Reserved for search, ignored
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessageList, array{}>
	 * @throws OCSBadRequestException Unknown parameter value
	 *
	 * 200: Messages returned
	 * 400: Unknown parameter value
	 *
	 * @psalm-suppress PossiblyUnusedParam $q is reserved, see above
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/messages')]
	public function index(
		?string $filter = null,
		?string $sort = null,
		?string $direction = null,
		int $offset = 0,
		?int $limit = null,
		?string $messageId = null,
		?string $status = null,
		?string $q = null,
	): DataResponse {
		try {
			$query = ListQuery::messages($filter ?? $status, $sort, $direction, $offset, $limit);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		if ($messageId !== null) {
			// A query parameter rather than a path segment: an RFC Message-ID
			// contains '@' and angle brackets.
			$found = $this->mapper->findSummaryByMessageId($this->uid(), $messageId);
			$items = $found === null ? [] : [$found];
			$total = count($items);
		} else {
			$items = $this->mapper->findPage($this->uid(), $query);
			$total = $this->mapper->countMatching($this->uid(), $query->filter);
		}
		return new DataResponse([
			'items' => array_map(static fn (MessageSummary $m): array => $m->jsonSerialize(), $items),
			'total' => $total,
			'offset' => $query->offset,
			'limit' => $query->limit,
		]);
	}

	/**
	 * Get a message in full, with the model's response and the bookings it is connected to
	 *
	 * @param int $id Id of the message
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessageDetail, array{}>
	 * @throws OCSNotFoundException Message not found
	 *
	 * 200: Message returned
	 * 404: Message not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/messages/{id}')]
	public function show(int $id): DataResponse {
		try {
			$message = $this->mapper->find($id, $this->uid());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
		$created = $this->bookingService->bookingsFromMessage($this->uid(), $message->getMessageId());
		return new DataResponse([
			'message' => $message->jsonSerialize(),
			'createdBookings' => self::rows($created),
			'relatedBookings' => self::rows($this->bookingService->bookingsByIds($this->uid(), $message->relatedBookingIdList())),
			'duplicates' => self::rows($this->bookingService->possibleDuplicates(
				$this->uid(),
				array_map(static fn (BookingSummary $b): Booking => $b->booking, $created),
			)),
			'updates' => $this->updateService->updatesFrom($message),
		]);
	}

	/**
	 * Get the retained email body for a message
	 *
	 * Deliberately not part of the list response: this is the bulky column, and
	 * the Messages view only needs it for the one row the user opened.
	 *
	 * @param int $id Id of the message
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessageBody, array{}>
	 * @throws OCSNotFoundException Message not found
	 *
	 * 200: Body returned
	 * 404: Message not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/messages/{id}/body')]
	public function body(int $id): DataResponse {
		try {
			$message = $this->mapper->find($id, $this->uid());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
		return new DataResponse(['id' => $id, 'bodyText' => $message->getBodyText()]);
	}

	/**
	 * Re-run the extraction for a message
	 *
	 * Uses the retained email body, so it neither re-reads the mailbox nor is
	 * blocked by the dedup ledger. The message is queued like any other: it goes
	 * to the model at once when the extraction limits allow, and waits its turn
	 * when they do not. The model answers asynchronously, so the result appears
	 * once the task completes.
	 *
	 * @param int $id Id of the message
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessage, array{}>
	 * @throws OCSNotFoundException Message not found
	 * @throws OCSBadRequestException The email body was not retained, or the message is already waiting for the model
	 *
	 * 200: Extraction queued
	 * 400: Message cannot be retried
	 * 404: Message not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/messages/{id}/retry')]
	public function retry(int $id): DataResponse {
		try {
			$this->ingestionService->retryMessage($this->uid(), $id);
			return new DataResponse($this->mapper->find($id, $this->uid())->jsonSerialize());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (\RuntimeException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Discard a message, so it is listed as discarded and no longer asks for attention
	 *
	 * For the rows a retry cannot help: an email that is genuinely about travel
	 * but carries nothing a booking needs will be refused again however often it
	 * is re-run. The row itself is kept — it is the dedup key, and deleting it
	 * would only have the next mailbox read ingest the same email again.
	 *
	 * @param int $id Id of the message
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessage, array{}>
	 * @throws OCSNotFoundException Message not found
	 *
	 * 200: Message discarded
	 * 404: Message not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/messages/{id}/discard')]
	public function discard(int $id): DataResponse {
		try {
			return new DataResponse($this->ingestionService->discardMessage($this->uid(), $id, true)->jsonSerialize());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
	}

	/**
	 * Restore a discarded message to where it was listed before
	 *
	 * Also takes back the user's rejection of any update the message proposed.
	 *
	 * @param int $id Id of the message
	 * @return DataResponse<Http::STATUS_OK, TravelManagerMessage, array{}>
	 * @throws OCSNotFoundException Message not found
	 * @throws OCSBadRequestException Its updates have nothing left to change
	 *
	 * 200: Message restored
	 * 400: Its updates have nothing left to change
	 * 404: Message not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/messages/{id}/discard')]
	public function restore(int $id): DataResponse {
		try {
			$message = $this->mapper->find($id, $this->uid());
			$isWaiting = $this->updateService->reopenAllFrom($this->uid(), $message->getMessageId());
			if (!$isWaiting && !$message->getDiscarded()) {
				throw new OCSBadRequestException('This update has nothing left to change on the booking.');
			}
			return new DataResponse($this->ingestionService->discardMessage($this->uid(), $id, false)->jsonSerialize());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
	}

	/**
	 * @param list<BookingSummary> $bookings
	 * @return list<TravelManagerBookingSummary>
	 */
	private static function rows(array $bookings): array {
		return array_map(static fn (BookingSummary $b): array => $b->jsonSerialize(), $bookings);
	}

	private function uid(): string {
		return $this->userId ?? '';
	}
}
