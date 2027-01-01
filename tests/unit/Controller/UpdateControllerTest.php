<?php

declare(strict_types=1);

namespace Controller;

use OCA\TravelManager\Controller\UpdateController;
use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Exception\UpdateRefusedException;
use OCA\TravelManager\Service\BookingUpdateService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** How the four decisions answer; what they do is BookingUpdateServiceTest's. */
final class UpdateControllerTest extends TestCase {
	private BookingUpdateService&MockObject $service;
	private UpdateController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(BookingUpdateService::class);
		$this->controller = new UpdateController('travelmanager', $this->createMock(IRequest::class), $this->service, 'alice');
	}

	public function testEachAnswersWithTheBooking(): void {
		$booking = new Booking();
		$booking->setId(12);
		$this->service->expects($this->once())->method('apply')->with('alice', 5, 'abc')->willReturn($booking);
		$this->assertSame(12, $this->controller->apply(5, 'abc')->getData()['id']);
		foreach (['reject', 'reopen', 'undo'] as $action) {
			$this->service->expects($this->once())->method($action)->with('alice', 5)->willReturn($booking);
			$this->assertSame(12, $this->controller->$action(5)->getData()['id']);
		}
	}

	public function testARefusalSaysWhy(): void {
		$this->service->method('undo')->willThrowException(new UpdateRefusedException('Undo the newer one first.'));
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Undo the newer one first.');
		$this->controller->undo(5);
	}

	public function testAnUnknownUpdateIsNotFound(): void {
		$this->service->method('reject')->willThrowException(new DoesNotExistException('no'));
		$this->expectException(OCSNotFoundException::class);
		$this->controller->reject(5);
	}
}
