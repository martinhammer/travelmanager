<?php

declare(strict_types=1);

namespace Integration\Db;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdate;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Db\ProcessedMessageMapper;
use OCA\TravelManager\Db\Trip;
use OCA\TravelManager\Db\TripMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Queries against a real database, so these need a server checkout with the app
 * enabled (what the phpunit-* workflows set up) and are skipped without one.
 *
 * Two users throughout: everything a test stores for USER is also worth nothing
 * if OTHER can see it.
 */
abstract class MapperTestCase extends TestCase {
	protected const USER = 'tm-test-user';
	protected const OTHER = 'tm-test-other';

	protected BookingMapper $bookings;
	protected ProcessedMessageMapper $messages;
	protected TripMapper $trips;
	protected BookingUpdateMapper $updates;

	protected function setUp(): void {
		parent::setUp();
		if (!class_exists(\OC::class)) {
			self::markTestSkipped('Needs a Nextcloud server checkout');
		}
		$db = \OCP\Server::get(IDBConnection::class);
		$this->bookings = new BookingMapper($db);
		$this->messages = new ProcessedMessageMapper($db);
		$this->trips = new TripMapper($db);
		$this->updates = new BookingUpdateMapper($db);
		$this->wipe();
	}

	protected function tearDown(): void {
		if (isset($this->bookings)) {
			$this->wipe();
		}
		parent::tearDown();
	}

	private function wipe(): void {
		foreach ([self::USER, self::OTHER] as $user) {
			$this->bookings->deleteAllForUser($user);
			$this->messages->deleteAllForUser($user);
			$this->trips->deleteAllForUser($user);
			$this->updates->deleteAllForUser($user);
		}
	}

	/**
	 * @param array<string, mixed> $values property => value, dates as strings
	 */
	protected function booking(array $values = [], string $user = self::USER): int {
		$booking = new Booking();
		$booking->setUserId($user);
		$this->fill($booking, $values + [
			'type' => 'flight',
			'status' => Booking::STATUS_ACTIVE,
			'reviewState' => Booking::REVIEW_CONFIRMED,
			'createdAt' => '2026-01-01 00:00:00',
			'details' => '{"segments":[]}',
		]);
		return $this->bookings->insert($booking)->getId();
	}

	/**
	 * @param array<string, mixed> $values
	 */
	protected function message(array $values = [], string $user = self::USER): int {
		static $sequence = 0;
		$message = new ProcessedMessage();
		$message->setUserId($user);
		$this->fill($message, $values + [
			'mailbox' => 'INBOX',
			'messageId' => '<' . (string)(++$sequence) . '@example.com>',
			'status' => ProcessedMessage::STATUS_PROCESSED,
		]);
		return $this->messages->insert($message)->getId();
	}

	protected function trip(string $name, string $user = self::USER): int {
		$trip = new Trip();
		$trip->setUserId($user);
		$trip->setName($name);
		return $this->trips->insert($trip)->getId();
	}

	/**
	 * @param array<string, mixed> $values
	 */
	protected function update(int $bookingId, array $values = [], string $user = self::USER): int {
		$update = new BookingUpdate();
		$update->setUserId($user);
		$update->setBookingId($bookingId);
		$this->fill($update, $values + [
			'sourceMessageId' => '<update@example.com>',
			'sentAt' => '2026-01-02 00:00:00',
			'extracted' => '[]',
		]);
		return $this->updates->insert($update)->getId();
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function fill(Booking|BookingUpdate|ProcessedMessage $entity, array $values): void {
		foreach ($values as $property => $value) {
			$isDate = is_string($value) && preg_match('/(At|Date)$/', $property) === 1;
			$entity->{'set' . ucfirst($property)}($isDate ? new \DateTime($value) : $value);
		}
	}

	/**
	 * The ids of list rows, in order.
	 *
	 * @param list<\JsonSerializable> $rows
	 * @return list<int>
	 */
	protected static function ids(array $rows): array {
		return array_map(static fn (\JsonSerializable $row): int => $row->jsonSerialize()['id'], $rows);
	}
}
