<?php

declare(strict_types=1);

namespace Integration\Db;

use OCA\TravelManager\Db\BookingUpdate;

/**
 * The rows of `travelmanager_updates` on a real database.
 */
final class BookingUpdateMapperTest extends MapperTestCase {
	public function testARowComesBackAsItWasStored(): void {
		$this->update(7, [
			'sourceMessageId' => '<b@example.com>',
			'sentAt' => '2027-03-01 09:30:00',
			'extracted' => '[{"status":"changed","details":{"segments":[{"origin":"Zürich"}]}}]',
			'state' => 'applied',
			'changes' => '[{"kind":"field","path":"provider","before":null,"after":"KLM"}]',
			'createdAt' => '2027-03-01 09:35:00',
			'decidedAt' => '2027-03-02 10:00:00',
		]);

		[$row] = $this->updates->findAllOldestFirst(self::USER);
		self::assertSame(7, $row->getBookingId());
		self::assertSame('<b@example.com>', $row->getSourceMessageId());
		self::assertSame('2027-03-01 09:30:00', $row->getSentAt()?->format('Y-m-d H:i:s'));
		self::assertSame('[{"status":"changed","details":{"segments":[{"origin":"Zürich"}]}}]', $row->getExtracted());
		self::assertSame('applied', $row->getState());
		self::assertNull($row->getReason());
		self::assertSame('[{"kind":"field","path":"provider","before":null,"after":"KLM"}]', $row->getChanges());
		self::assertSame('2027-03-02 10:00:00', $row->getDecidedAt()?->format('Y-m-d H:i:s'));
	}

	public function testANewRowIsPending(): void {
		$this->update(7);

		[$row] = $this->updates->findAllOldestFirst(self::USER);
		self::assertSame(BookingUpdate::STATE_PENDING, $row->getState());
		self::assertNull($row->getChanges());
		self::assertNull($row->getDecidedAt());
	}

	public function testTheListAndTheCountAreOneUsersOldestFirst(): void {
		$first = $this->update(7);
		$this->update(7, [], self::OTHER);
		$second = $this->update(8);

		self::assertSame([$first, $second], $this->updateIds(self::USER));
		self::assertSame(2, $this->updates->countForUser(self::USER));
		self::assertSame(1, $this->updates->countForUser(self::OTHER));
	}

	public function testDeletingForOneBookingLeavesTheOthers(): void {
		$this->update(7);
		$this->update(7);
		$kept = $this->update(8);
		$others = $this->update(7, [], self::OTHER);

		$this->updates->deleteForBooking(self::USER, 7);

		self::assertSame([$kept], $this->updateIds(self::USER));
		self::assertSame([$others], $this->updateIds(self::OTHER));
	}

	public function testDeletingAllIsOneUsers(): void {
		$this->update(7);
		$others = $this->update(7, [], self::OTHER);

		$this->updates->deleteAllForUser(self::USER);

		self::assertSame([], $this->updateIds(self::USER));
		self::assertSame([$others], $this->updateIds(self::OTHER));
	}

	/** @return list<int> */
	private function updateIds(string $user): array {
		return array_values(array_map(static fn (BookingUpdate $u): int => $u->getId(), $this->updates->findAllOldestFirst($user)));
	}
}
