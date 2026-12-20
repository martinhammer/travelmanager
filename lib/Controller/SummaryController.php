<?php

declare(strict_types=1);

namespace OCA\TravelManager\Controller;

use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Service\BookingService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The counts the navigation and the filters show. Their own endpoint because
 * the client only holds the pages it has loaded, and cannot count the rest.
 *
 * @psalm-import-type TravelManagerSummary from \OCA\TravelManager\ResponseDefinitions
 *
 * @psalm-suppress UnusedClass
 */
class SummaryController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private BookingService $bookingService,
		private ProcessedMessageMapper $messageMapper,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Count the current user's bookings and messages, and what awaits attention
	 *
	 * @return DataResponse<Http::STATUS_OK, TravelManagerSummary, array{}>
	 *
	 * 200: Counts returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/summary')]
	public function index(): DataResponse {
		$uid = $this->userId ?? '';
		return new DataResponse([
			'draftBookings' => $this->bookingService->countBookings($uid, 'draft'),
			'messagesNeedingAttention' => $this->messageMapper->countMatching($uid, 'attention'),
			'possibleDuplicates' => $this->bookingService->countBookings($uid, 'duplicates'),
			'bookingTypes' => $this->bookingService->bookingTypes($uid),
			'messages' => $this->messageMapper->countMatching($uid, 'all'),
			'bookings' => $this->bookingService->countBookings($uid, 'all'),
		]);
	}
}
