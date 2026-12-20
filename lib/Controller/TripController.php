<?php

declare(strict_types=1);

namespace OCA\TravelManager\Controller;

use OCA\TravelManager\Service\BookingService;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\TripSummary;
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
 * @psalm-import-type TravelManagerTrip from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerTripDetail from \OCA\TravelManager\ResponseDefinitions
 * @psalm-import-type TravelManagerTripSummary from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class TripController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private BookingService $bookingService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List all of the current user's trips, each with the dates, types and number of its bookings
	 *
	 * @return DataResponse<Http::STATUS_OK, list<TravelManagerTripSummary>, array{}>
	 *
	 * 200: Trips returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/trips')]
	public function index(): DataResponse {
		return new DataResponse(array_map(
			static fn (TripSummary $t): array => $t->jsonSerialize(),
			$this->bookingService->listTrips($this->uid()),
		));
	}

	/**
	 * Get a trip with its bookings in travel order
	 *
	 * @param int $id Id of the trip
	 * @return DataResponse<Http::STATUS_OK, TravelManagerTripDetail, array{}>
	 * @throws OCSNotFoundException Trip not found
	 *
	 * 200: Trip returned
	 * 404: Trip not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/trips/{id}')]
	public function show(int $id): DataResponse {
		try {
			$trip = $this->bookingService->getTrip($this->uid(), $id);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
		return new DataResponse([
			'trip' => $trip->jsonSerialize(),
			'bookings' => array_map(
				static fn (BookingSummary $b): array => $b->jsonSerialize(),
				$this->bookingService->bookingsOfTrip($this->uid(), $id),
			),
		]);
	}

	/**
	 * Create a trip
	 *
	 * @param string $name Name of the trip
	 * @param string|null $notes Optional notes
	 * @param string|null $type Trip type: work or leisure
	 * @param string|null $color Trip colour as #rrggbb
	 * @return DataResponse<Http::STATUS_OK, TravelManagerTrip, array{}>
	 * @throws OCSBadRequestException Unknown trip type, malformed colour or over-long name
	 *
	 * 200: Trip created
	 * 400: Unknown trip type, malformed colour or over-long name
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/trips')]
	public function create(string $name, ?string $notes = null, ?string $type = null, ?string $color = null): DataResponse {
		try {
			$trip = $this->bookingService->createTrip($this->uid(), $name, $notes, $type, $color);
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
		return new DataResponse($trip->jsonSerialize());
	}

	/**
	 * Update a trip
	 *
	 * @param int $id Id of the trip
	 * @param string|null $name New name
	 * @param string|null $notes New notes
	 * @param string|null $type New type: work, leisure, or '' to clear
	 * @param string|null $color New colour as #rrggbb, or '' to clear
	 * @return DataResponse<Http::STATUS_OK, TravelManagerTrip, array{}>
	 * @throws OCSNotFoundException Trip not found
	 * @throws OCSBadRequestException Unknown trip type, malformed colour or over-long name
	 *
	 * 200: Trip updated
	 * 400: Unknown trip type, malformed colour or over-long name
	 * 404: Trip not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/trips/{id}')]
	public function update(int $id, ?string $name = null, ?string $notes = null, ?string $type = null, ?string $color = null): DataResponse {
		// Only supplied fields are touched, so an omitted one keeps its value.
		// Type and colour are clearable, and the empty string is how that is said
		// — null here means "not supplied", which is a different request.
		$values = array_filter([
			'name' => $name,
			'notes' => $notes,
			'type' => $type,
			'color' => $color,
		], static fn ($v): bool => $v !== null);
		try {
			$trip = $this->bookingService->updateTrip($this->uid(), $id, $values);
			return new DataResponse($trip->jsonSerialize());
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		} catch (\InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		}
	}

	/**
	 * Delete a trip (member bookings are unlinked, not deleted)
	 *
	 * @param int $id Id of the trip
	 * @return DataResponse<Http::STATUS_OK, array{success: bool}, array{}>
	 * @throws OCSNotFoundException Trip not found
	 *
	 * 200: Trip deleted
	 * 404: Trip not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/trips/{id}')]
	public function destroy(int $id): DataResponse {
		try {
			$this->bookingService->deleteTrip($this->uid(), $id);
			return new DataResponse(['success' => true]);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException();
		}
	}

	private function uid(): string {
		return $this->userId ?? '';
	}
}
