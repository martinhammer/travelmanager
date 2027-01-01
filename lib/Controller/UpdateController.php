<?php

declare(strict_types=1);

namespace OCA\TravelManager\Controller;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Exception\UpdateRefusedException;
use OCA\TravelManager\Service\BookingUpdateService;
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
 * The user's decisions on what later emails say about their bookings. Each answers
 * with the booking as it then is.
 *
 * @psalm-import-type TravelManagerBooking from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class UpdateController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private BookingUpdateService $updateService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Apply an update to its booking
	 *
	 * @param int $id Id of the update
	 * @param string $token The token of the changes the user was shown; refused without one, or when they are no longer the same
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Update not found
	 * @throws OCSBadRequestException The update cannot be applied; the message says why
	 *
	 * 200: Update applied, and the booking returned
	 * 400: The update cannot be applied; the message says why
	 * 404: Update not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/updates/{id}/apply')]
	public function apply(int $id, string $token = ''): DataResponse {
		return new DataResponse($this->decide(fn (string $userId): Booking => $this->updateService->apply($userId, $id, $token)));
	}

	/**
	 * Reject an update, leaving the booking as it is
	 *
	 * @param int $id Id of the update
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Update not found
	 * @throws OCSBadRequestException The update cannot be rejected; the message says why
	 *
	 * 200: Update rejected, and the booking returned
	 * 400: The update cannot be rejected; the message says why
	 * 404: Update not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/updates/{id}/reject')]
	public function reject(int $id): DataResponse {
		return new DataResponse($this->decide(fn (string $userId): Booking => $this->updateService->reject($userId, $id)));
	}

	/**
	 * Take the rejection of an update back
	 *
	 * @param int $id Id of the update
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Update not found
	 * @throws OCSBadRequestException The update was not rejected by the user, or its booking is put away
	 *
	 * 200: Update reopened, and the booking returned
	 * 400: The update was not rejected by the user, or its booking is put away
	 * 404: Update not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/updates/{id}/reopen')]
	public function reopen(int $id): DataResponse {
		return new DataResponse($this->decide(fn (string $userId): Booking => $this->updateService->reopen($userId, $id)));
	}

	/**
	 * Undo the latest update applied to a booking, which then waits for a decision again
	 *
	 * @param int $id Id of the update
	 * @return DataResponse<Http::STATUS_OK, TravelManagerBooking, array{}>
	 * @throws OCSNotFoundException Update not found
	 * @throws OCSBadRequestException The update cannot be undone; the message says why
	 *
	 * 200: Update undone, and the booking returned
	 * 400: The update cannot be undone; the message says why
	 * 404: Update not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/updates/{id}/undo')]
	public function undo(int $id): DataResponse {
		return new DataResponse($this->decide(fn (string $userId): Booking => $this->updateService->undo($userId, $id)));
	}

	/**
	 * @param \Closure(string): Booking $decision
	 * @return TravelManagerBooking
	 * @throws OCSNotFoundException
	 * @throws OCSBadRequestException
	 */
	private function decide(\Closure $decision): array {
		try {
			return $decision($this->userId ?? '')->jsonSerialize();
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (UpdateRefusedException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}
}
