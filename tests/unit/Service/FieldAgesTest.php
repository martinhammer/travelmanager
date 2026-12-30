<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\Dto\AppliedUpdate;
use OCA\TravelManager\Service\Dto\UpdateChange;
use OCA\TravelManager\Service\FieldAges;
use PHPUnit\Framework\TestCase;

/** Which email last set a value, across everything applied since. Pure. */
final class FieldAgesTest extends TestCase {
	private const DAY = ['2027-01-01T00:00:00', '2027-01-02T00:00:00', '2027-01-03T00:00:00', '2027-01-04T00:00:00'];

	private static function field(string $path, mixed $before = 'a', mixed $after = 'b'): UpdateChange {
		return new UpdateChange(UpdateChange::FIELD, $path, $before, $after);
	}

	public function testAValueNobodyChangedIsAsOldAsTheBooking(): void {
		self::assertSame(self::DAY[0], (new FieldAges(self::DAY[0]))->of('segments.0.seat'));
		self::assertNull((new FieldAges(null))->of('segments.0.seat'));
	}

	public function testTheLastUpdateToTouchAValueSetsItsAge(): void {
		$ages = new FieldAges(self::DAY[0], [
			new AppliedUpdate(self::DAY[2], [self::field('segments.0.seat'), new UpdateChange(UpdateChange::ADD_PASSENGER, 'passengers.1', null, ['name' => 'Kari Nordmann'])]),
			new AppliedUpdate(self::DAY[1], [self::field('segments.1.seat')]),
		]);
		self::assertSame(self::DAY[2], $ages->of('segments.0.seat'));
		self::assertSame(self::DAY[1], $ages->of('segments.1.seat'));
		self::assertSame(self::DAY[0], $ages->of('segments.0.gate'));
		self::assertSame(self::DAY[2], $ages->of('passengers.1.name'));
		self::assertSame(self::DAY[0], $ages->of('passengers.10.name'));
		self::assertSame(self::DAY[2], $ages->ofLeg(0));
		self::assertNull($ages->ofLegSet());
	}

	public function testPositionsAreFollowedBackThroughMovedLegs(): void {
		$ages = new FieldAges(self::DAY[0], [
			// Three legs: the last gets a seat.
			new AppliedUpdate(self::DAY[1], [self::field('segments.2.seat')]),
			// The first becomes two, so it is now at 3.
			new AppliedUpdate(self::DAY[2], [new UpdateChange(UpdateChange::REPLACE_LEGS, 'segments.0-0', [['a']], [['b'], ['c']])]),
			// One is added at the end (4) and sorted to the front.
			new AppliedUpdate(self::DAY[3], [
				new UpdateChange(UpdateChange::ADD_LEG, 'segments.4', null, ['d']),
				new UpdateChange(UpdateChange::ORDER_LEGS, 'segments', null, [4, 0, 1, 2, 3]),
			]),
		]);
		self::assertSame(
			[self::DAY[3], self::DAY[2], self::DAY[2], self::DAY[0], self::DAY[1]],
			array_map(static fn (int $leg): ?string => $ages->of('segments.' . (string)$leg . '.seat'), range(0, 4)),
		);
		self::assertSame(self::DAY[1], $ages->ofLeg(4));
		self::assertSame(self::DAY[3], $ages->ofLegSet());
	}

	public function testCancellingALegSettlesAllOfIt(): void {
		$ages = new FieldAges(self::DAY[0], [new AppliedUpdate(self::DAY[1], [new UpdateChange(UpdateChange::CANCEL_LEG, 'segments.0.cancelled', null, true)])]);
		self::assertSame(self::DAY[1], $ages->of('segments.0.departureLocal'));
		self::assertSame(self::DAY[0], $ages->of('segments.1.departureLocal'));
	}

	public function testASeatThatOnlyMovedToTheListIsAsOldAsItWas(): void {
		$ages = new FieldAges(self::DAY[0], [new AppliedUpdate(self::DAY[2], [
			self::field('segments.0.seat', '12A', null),
			self::field('segments.0.seats.0', null, ['passenger' => 'Ola Nordmann', 'seat' => '12A']),
			self::field('segments.0.seats.1', null, ['passenger' => 'Kari Nordmann', 'seat' => '12B']),
		])]);
		self::assertSame(self::DAY[0], $ages->of('segments.0.seats.0.seat'));
		self::assertSame(self::DAY[2], $ages->of('segments.0.seats.1.seat'));
	}
}
