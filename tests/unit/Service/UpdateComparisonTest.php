<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\UpdateComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What counts as saying the same thing. Pure. */
final class UpdateComparisonTest extends TestCase {
	/**
	 * @return list<array{?string, ?string, ?bool}>
	 */
	public static function places(): array {
		return [
			['OSL', 'OSL', true],
			['OSL', 'BRU', false],
			['Oslo (OSL)', 'OSL', true],
			['Oslo (OSL)', 'OSLO GARDERMOEN', true],
			['Oslo', 'OSLO GARDERMOEN', true],
			['OSL', 'OSLO GARDERMOEN', null],
			['Nice Côte d’Azur Airport, Terminal 1', "NICE COTE D'AZUR", true],
			['Brussels BRU', 'Zaventem (BRU)', true],
			['Brussels BRU', 'BRU', true],
			['Brussels BRU', 'Oslo (OSL)', false],
			['New York USA', 'New York (JFK)', true],
			['Berlin ZOB', 'München ZOB', false],
			['Bergen', 'Oslo', false],
			['Bergen Airport', 'Oslo Airport', false],
			['Airport', 'Oslo', null],
			[null, 'Oslo', null],
			['Tromsø', 'TROMSO', true],
			['Москва', 'москва', true],
		];
	}

	#[DataProvider('places')]
	public function testPlaces(?string $a, ?string $b, ?bool $same): void {
		self::assertSame($same, UpdateComparison::samePlace($a, $b));
		self::assertSame($same, UpdateComparison::samePlace($b, $a));
	}

	/**
	 * @return list<array{string, string, bool, bool}>
	 */
	public static function names(): array {
		return [
			// a, b, the same, one within the other
			['Nordmann Ola Mr (ADT)', 'Ola Nordmann', true, true],
			['NORDMANN/KARIMS', 'Kari Nordmann', true, true],
			['Anne-Marie Lunde', 'LUNDE ANNEMARIE', true, true],
			["Sean O'Brien", 'OBRIEN SEAN', true, true],
			['Kåre Ås', 'KARE AS', true, true],
			['Ola Nordmann', 'Kari Nordmann', false, false],
			['Ola Per Nordmann', 'Ola Nordmann', false, true],
			['O. Nordmann', 'Ola Nordmann', false, true],
			['O. N.', 'Ola Nordmann', false, false],
			['Kari', 'Kari Nordmann', false, true],
			['Nordman Ola', 'Nordmann Ola', false, false],
			['Mr', 'Mr', false, false],
		];
	}

	#[DataProvider('names')]
	public function testNames(string $a, string $b, bool $same, bool $contains): void {
		self::assertSame($same, UpdateComparison::sameName($a, $b));
		self::assertSame($same, UpdateComparison::sameName($b, $a));
		self::assertSame($contains, UpdateComparison::nameContains($a, $b));
		self::assertSame($contains, UpdateComparison::nameContains($b, $a));
	}

	public function testServiceNumbersWithAndWithoutTheCarrier(): void {
		foreach ([['SK123', '123'], ['SK 123', 'sk0123'], ['KD-74', 'KD74'], ['U21234', '1234'], ['9567', 'IC 9567']] as [$a, $b]) {
			self::assertTrue(UpdateComparison::sameService($a, $b), $a . ' = ' . $b);
		}
		foreach ([['SK123', 'KL123'], ['SK123', 'SK124'], [null, 'SK123'], [null, null]] as [$a, $b]) {
			self::assertFalse(UpdateComparison::sameService($a, $b));
		}
	}

	public function testCodesAndText(): void {
		self::assertTrue(UpdateComparison::sameCode('12 A', '012a', 'seat'));
		self::assertTrue(UpdateComparison::sameCode('Terminal 2', 'T2', 'terminal'));
		self::assertTrue(UpdateComparison::sameCode('Gate B12', 'B12', 'gate'));
		self::assertFalse(UpdateComparison::sameCode('12A', '12B', 'seat'));

		self::assertTrue(UpdateComparison::saysNoMore('1 bag', '1 bag 23 kg'));
		self::assertTrue(UpdateComparison::saysNoMore('23kg', '1 bag, 23 KG'));
		self::assertFalse(UpdateComparison::saysNoMore('1 bag 23 kg', '1 bag'));
	}

	/**
	 * @return array<string, array{?string, string, array{string, bool}|null}>
	 */
	public static function times(): array {
		return [
			'the same' => ['2027-04-10T09:00:00', '2027-04-10T09:00', null],
			'another time' => ['2027-04-10T09:00:00', '2027-04-10T11:00:00', ['2027-04-10T11:00:00', false]],
			'a bare date on the same day' => ['2027-04-10T09:00:00', '2027-04-10T00:00:00', null],
			'a bare date on another day' => ['2027-04-10T09:00:00', '2027-04-11T00:00:00', ['2027-04-11T09:00:00', false]],
			'a time where only the day was known' => ['2027-04-10T00:00:00', '2027-04-10T09:00:00', ['2027-04-10T09:00:00', true]],
			'nothing yet' => [null, '2027-04-10T09:00:00', ['2027-04-10T09:00:00', true]],
			'not a date' => ['2027-04-10T09:00:00', 'tomorrow', null],
			'no such day' => ['2027-04-10T09:00:00', '2027-02-30T09:00:00', null],
		];
	}

	/**
	 * @param array{string, bool}|null $expected
	 */
	#[DataProvider('times')]
	public function testTimes(?string $current, string $incoming, ?array $expected): void {
		self::assertSame($expected, UpdateComparison::newTime($current, $incoming));
	}
}
