<?php

declare(strict_types=1);

namespace OCA\TravelManager\Controller;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\BookingUpdateService;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\TripSummary;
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
 * @psalm-import-type TravelManagerBooking from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerBookingDetail from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerBookingList from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerBookingSummary from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class BookingController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private BookingService $bookingService,
		private ProcessedMessageMapper $messageMapper,
		private BookingUpdateService $updateService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the current user's bookings, one page at a time
	 *
	 * @param string|null $filter Which bookings: all (default), or one of three that share them out: review (drafts, possible duplicates and bookings with an update to decide on), settled (confirmed, with nothing to review), put_away (archived or discarded); or visible (all but put_away)
	 * @param string|null $type Only bookings of this type, or all
	 * @param string|null $trip Only bookings of this trip id, none for bookings without a trip, or link:<id> for the trip's bookings plus the confirmed ones without a trip
	 * @param string|null $sort Order by travel (default), added, title, trip, type, provider, reference or reviewState
	 * @param string|null $direction asc, desc, or for travel also smart: upcoming first, then past. Travel defaults to smart when today is given
	 * @param string|null $today The user's local date as YYYY-MM-DD, required for the smart order
	 * @param string|null $from With to: only bookings overlapping this range, first day as YYYY-MM-DD
	 * @param string|null $to Last day of the range as YYYY-MM-DD
	 * @param bool $details Include each booking's type-specific details; only with a range
	 * @param int $offset How many bookings to skip
	 * @param int|null $limit Page size from 1 to 500; 100 by default, 500 for a range
	 * @param string|null $reviewState Deprecated alias of filter
	 * @param string|null $q Reserved for search, ignored
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBookingList, array{}>
	 * @throws OCSBadRequestException Unknown or malformed parameter
	 *
	 * 200: Bookings returned
	 * 400: Unknown or malformed parameter
	 *
	 * @psalm-suppress PossiblyUnusedParam $q is reserved, see above
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/bookings')]
	public function index(
		?string $filter = null,
		?string $type = null,
		?string $trip = null,
		?string $sort = null,
		?string $direction = null,
		?string $today = null,
		?string $from = null,
		?string $to = null,
		bool $details = false,
		int $offset = 0,
		?int $limit = null,
		?string $reviewState = null,
		?string $q = null,
	): DataResponse {
		try {
			$query = ListQuery::bookings($filter ?? $reviewState, $type, $trip, $sort, $direction, $today, $from, $to, $details, $offset, $limit);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		$page = $this->bookingService->listBookings($this->uid(), $query);
		return new DataResponse([
			'items' => self::rows($page['items']),
			'total' => $page['total'],
			'offset' => $query->offset,
			'limit' => $query->limit,
		]);
	}

	/**
	 * Get a booking in full, with the email it came from, its trip, the bookings it may duplicate and what later emails say about it
	 *
	 * @param int $id Id of the booking
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBookingDetail, array{}>
	 * @throws OCSNotFoundException Booking not found
	 *
	 * 200: Booking returned
	 * 404: Booking not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/bookings/{id}')]
	public function show(int $id): DataResponse {
		try {
			$booking = $this->bookingService->getBooking($this->uid(), $id);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
		$sourceId = $booking->getSourceMessageId();
		$source = $sourceId === null ? null : $this->messageMapper->findSummaryByMessageId($this->uid(), $sourceId);
		return new DataResponse([
			'booking' => $booking->jsonSerialize(),
			'sourceMessage' => $source?->jsonSerialize(),
			'duplicates' => self::rows($this->bookingService->possibleDuplicates($this->uid(), [$booking])),
			'trip' => $this->tripOf($booking)?->jsonSerialize(),
			'updates' => $this->updateService->updatesOf($booking),
		]);
	}

	/**
	 * Update a draft booking's editable fields
	 *
	 * @param int $id Id of the booking
	 * @param string|null $title New title
	 * @param string|null $provider New provider
	 * @param string|null $bookingReference New booking reference
	 * @param string|null $confirmationNumber New confirmation number
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Booking not found
	 * @throws OCSBadRequestException A value is longer than 255 characters
	 *
	 * 200: Booking updated
	 * 400: A value is longer than 255 characters
	 * 404: Booking not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/bookings/{id}')]
	public function update(int $id, ?string $title = null, ?string $provider = null, ?string $bookingReference = null, ?string $confirmationNumber = null): DataResponse {
		$values = array_filter([
			'title' => $title,
			'provider' => $provider,
			'bookingReference' => $bookingReference,
			'confirmationNumber' => $confirmationNumber,
		], static fn ($v): bool => $v !== null);
		try {
			$this->bookingService->updateBookingFields($this->uid(), $id, $values);
			return new DataResponse($this->serialize($id));
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Move a booking to a review state
	 *
	 * Discarding and archiving are soft: the booking is kept and can be moved
	 * back, and a later email about it will not resurrect it as a fresh draft.
	 *
	 * @param int $id Id of the booking
	 * @param string $reviewState Target state: draft, confirmed, discarded or archived
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Booking not found
	 * @throws OCSBadRequestException Unknown review state
	 *
	 * 200: Booking updated
	 * 400: Unknown review state
	 * 404: Booking not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/bookings/{id}/review')]
	public function review(int $id, string $reviewState): DataResponse {
		try {
			$this->bookingService->setReviewState($this->uid(), $id, $reviewState);
			return new DataResponse($this->serialize($id));
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Take a booking out of its group of possible duplicates
	 *
	 * Removes only this booking; any others in the group stay grouped, since
	 * saying one is different does not settle what the rest claim about each
	 * other. Not a review transition — the two state axes stay orthogonal, and
	 * this is neither a fact about the booking nor a decision about keeping it.
	 *
	 * @param int $id Id of the booking to remove from the group
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Booking not found
	 *
	 * 200: Booking removed from the group
	 * 404: Booking not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/bookings/{id}/duplicate')]
	public function leaveDuplicateGroup(int $id): DataResponse {
		try {
			$this->bookingService->leaveDuplicateGroup($this->uid(), $id);
			return new DataResponse($this->serialize($id));
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
	}

	/**
	 * Delete a booking permanently
	 *
	 * Unlike discarding this leaves no tombstone, so a later email about the
	 * same booking will re-create it as a draft.
	 *
	 * @param int $id Id of the booking
	 * @return DataResponse<Http::STATUS_OK, array{success: bool}, array{}>
	 * @throws OCSNotFoundException Booking not found
	 *
	 * 200: Booking deleted
	 * 404: Booking not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/bookings/{id}')]
	public function destroy(int $id): DataResponse {
		try {
			$this->bookingService->purge($this->uid(), $id);
			return new DataResponse(['success' => true]);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
	}

	/**
	 * Link a booking to a trip, or unlink it when tripId is null
	 *
	 * Only confirmed bookings can be linked; unlinking is allowed from any state.
	 *
	 * @param int $id Id of the booking
	 * @param int|null $tripId Id of the trip to link, or null to unlink
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Booking or trip not found
	 * @throws OCSBadRequestException Booking is not confirmed
	 *
	 * 200: Booking linked
	 * 400: Booking is not confirmed
	 * 404: Booking or trip not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/bookings/{id}/trip')]
	public function assignTrip(int $id, ?int $tripId = null): DataResponse {
		try {
			$this->bookingService->assignBookingToTrip($this->uid(), $id, $tripId);
			return new DataResponse($this->serialize($id));
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/** The booking's trip, or null when it has none or the trip has just been deleted. */
	private function tripOf(Booking $booking): ?TripSummary {
		$tripId = $booking->getTripId();
		if ($tripId === null) {
			return null;
		}
		try {
			return $this->bookingService->getTrip($this->uid(), $tripId);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @param list<BookingSummary> $bookings
	 * @return list<TravelManagerBookingSummary>
	 */
	private static function rows(array $bookings): array {
		return array_map(static fn (BookingSummary $b): array => $b->jsonSerialize(), $bookings);
	}

	/**
	 * @return TravelManagerBooking
	 * @throws DoesNotExistException
	 */
	private function serialize(int $bookingId): array {
		return $this->bookingService->getBooking($this->uid(), $bookingId)->jsonSerialize();
	}

	private function uid(): string {
		return $this->userId ?? '';
	}
}
