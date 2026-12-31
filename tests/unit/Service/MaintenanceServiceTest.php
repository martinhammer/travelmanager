<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Db\TaskMapMapper;
use OCA\TravelManager\Service\ConfigService;
use OCA\TravelManager\Service\IngestionLogger;
use OCA\TravelManager\Service\MaintenanceService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class MaintenanceServiceTest extends TestCase {
	/** Without it the wiped mail is below the cursor, and never read again. */
	public function testAWipeSendsTheMailboxReadBackToTheStart(): void {
		$steps = [];
		$db = $this->createMock(IDBConnection::class);
		$db->method('commit')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'commit';
		});
		$config = $this->createMock(ConfigService::class);
		$config->expects($this->once())->method('resetCursor')->with('alice')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'reset';
		});

		$updates = $this->createMock(BookingUpdateMapper::class);
		$updates->expects($this->once())->method('deleteAllForUser')->with('alice');

		(new MaintenanceService(
			$this->createMock(BookingMapper::class),
			$updates,
			$this->createMock(ProcessedMessageMapper::class),
			$this->createMock(TaskMapMapper::class),
			$this->createMock(IngestionLogger::class),
			$config,
			$db,
		))->wipeUserData('alice');

		$this->assertSame(['commit', 'reset'], $steps);
	}
}
