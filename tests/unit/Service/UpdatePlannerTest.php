<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\BookingMatcher;
use OCA\TravelManager\Service\Dto\AppliedUpdate;
use OCA\TravelManager\Service\Dto\BookingState;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\UpdateChange;
use OCA\TravelManager\Service\Dto\UpdatePlan;
use OCA\TravelManager\Service\FieldAges;
use OCA\TravelManager\Service\UpdatePlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a later email changes on a booking. Pure. Every plan made here is also
 * applied, taken back and read again: see plan().
 *
 * All names, references and ticket numbers are made up.
 */
final class UpdatePlannerTest extends TestCase {
	private const CREATED = '2027-02-01T10:00:00';
	private const MARCH_1 = '2027-03-01T10:00:00';
	private const MARCH_3 = '2027-03-03T10:00:00';

	private UpdatePlanner $planner;

	protected function setUp(): void {
		parent::setUp();
		$this->planner = new UpdatePlanner(new BookingMatcher());
	}

	/* ---------------------------------------------------------------- helpers */

	/**
	 * @param array<array-key, mixed> $details
	 */
	private static function booking(array $details, string $type = 'flight', string $status = 'active'): BookingState {
		return new BookingState($type, $status, 'SAS', 'K7QX2M', null, $details);
	}

	/**
	 * @param array<array-key, mixed> $details
	 */
	private static function email(array $details, string $status = 'changed', ?string $reference = 'K7QX2M', ?string $confirmation = null): ExtractedUpdate {
		return new ExtractedUpdate($status, null, $reference, $confirmation, $details);
	}

	/**
	 * @param array<string, mixed> $more
	 * @return array<string, mixed>
	 */
	private static function leg(string $number, string $from, string $to, ?string $departure, ?string $arrival = null, array $more = []): array {
		return ['flightNumber' => $number, 'origin' => $from, 'destination' => $to, 'departureLocal' => $departure, 'arrivalLocal' => $arrival] + $more;
	}

	/**
	 * Oslo to Brussels and back.
	 *
	 * @param array<string, mixed> $first
	 * @return array<string, mixed>
	 */
	private static function returnTrip(array $first = []): array {
		return ['segments' => [
			self::leg('SK123', 'OSL', 'BRU', '2027-03-14T10:05:00', '2027-03-14T12:10:00', $first),
			self::leg('SK124', 'BRU', 'OSL', '2027-03-20T18:00:00', '2027-03-20T20:05:00'),
		]];
	}

	/**
	 * Plan, and check on the way what holds for every plan: the changes can be
	 * undone, also after a trip through JSON, and the email has nothing left to say
	 * once they are made.
	 *
	 * @param ExtractedUpdate|list<ExtractedUpdate> $entries
	 */
	private function plan(BookingState $current, ExtractedUpdate|array $entries, ?string $sentAt = self::MARCH_1, ?FieldAges $ages = null): UpdatePlan {
		$entries = is_array($entries) ? $entries : [$entries];
		$plan = $this->planner->plan($current, $entries, $sentAt, $ages ?? new FieldAges(self::CREATED));
		$after = $this->planner->apply($current, $plan);
		$undone = $this->planner->undo($after, self::stored($plan->changes));
		self::assertNotNull($undone);
		self::assertSame(self::comparable($current), self::comparable($undone));
		// Without ages, so that what was left out for being old is not in the way.
		if ($plan->replaced === []) {
			self::assertSame([], $this->planner->plan($after, $entries, $sentAt, new FieldAges(null))->changes, 'says something new twice');
		}
		return $plan;
	}

	/**
	 * @param list<UpdateChange> $changes
	 * @return list<UpdateChange>
	 */
	private static function stored(array $changes): array {
		$decoded = json_decode((string)json_encode($changes, JSON_INVALID_UTF8_SUBSTITUTE), true);
		self::assertIsArray($decoded);
		return array_values(array_filter(array_map(UpdateChange::fromJson(...), $decoded)));
	}

	/** Without what is null or empty: undo takes a value away, and does not say how it was missing. */
	private static function comparable(BookingState $state): mixed {
		$prune = static function (mixed $value) use (&$prune): mixed {
			if (!is_array($value)) {
				return $value;
			}
			$isList = array_is_list($value);
			$value = array_map($prune, $value);
			if ($isList) {
				return $value;
			}
			ksort($value);
			return array_filter($value, static fn (mixed $v): bool => $v !== null && $v !== []);
		};
		return json_decode((string)json_encode($prune(get_object_vars($state)), JSON_INVALID_UTF8_SUBSTITUTE), true);
	}

	/**
	 * @return list<array{string, string, mixed, mixed}>
	 */
	private static function told(UpdatePlan $plan): array {
		return array_map(static fn (UpdateChange $c): array => [$c->kind, $c->path, $c->before, $c->after], $plan->changes);
	}

	/**
	 * @return list<string|null>
	 */
	private static function numbers(BookingState $state): array {
		return array_column($state->details['segments'], 'flightNumber');
	}

	/* ------------------------------------------- one email for each traveller */

	/**
	 * After two real airline emails, one for each traveller of one booking.
	 *
	 * @return array<string, mixed>
	 */
	private static function travelDocuments(string $name, string $ticket, string $loyalty, ?string $seat = null): array {
		return [
			'passengers' => [['name' => $name, 'ticketNumber' => $ticket, 'baggage' => 'Small underseat cabin bag: 1PC', 'frequentFlyer' => $loyalty]],
			'segments' => [
				self::leg('XY1001', 'OSLO GARDERMOEN', "NICE COTE D'AZUR", '2027-04-10T09:00:00', '2027-04-10T12:10:00', ['seat' => $seat]),
				self::leg('XY1002', "NICE COTE D'AZUR", 'OSLO GARDERMOEN', '2027-04-17T13:00:00', '2027-04-17T16:15:00'),
			],
		];
	}

	public function testTheSecondTravellersEmailAddsThatTravellerAndNothingElse(): void {
		$current = self::booking(self::travelDocuments('Nordmann Ola Mr (ADT)', '000 1234567001', '900000001'));
		$plan = $this->plan($current, self::email(self::travelDocuments('Nordmann Kari Ms (ADT)', '000 1234567002', '900000002'), 'confirmed'));

		self::assertSame([['add_passenger', 'passengers.1', null, [
			'name' => 'Nordmann Kari Ms (ADT)',
			'ticketNumber' => '000 1234567002',
			'baggage' => 'Small underseat cabin bag: 1PC',
			'frequentFlyer' => '900000002',
		]]], self::told($plan));
		self::assertNull($plan->reason);
	}

	public function testBothTravellersKeepTheirSeat(): void {
		$current = self::booking(self::travelDocuments('Nordmann Ola Mr (ADT)', '000 1234567001', '900000001', '12A'));
		$plan = $this->plan($current, self::email(self::travelDocuments('Nordmann Kari Ms (ADT)', '000 1234567002', '900000002', '12B')));

		$leg = $this->planner->apply($current, $plan)->details['segments'][0];
		self::assertSame([
			['passenger' => 'Nordmann Ola Mr (ADT)', 'seat' => '12A'],
			['passenger' => 'Nordmann Kari Ms (ADT)', 'seat' => '12B'],
		], $leg['seats']);
		self::assertNull($leg['seat'] ?? null);
	}

	public function testASeatOnTheListChangesByTraveller(): void {
		$current = self::booking([
			'passengers' => [['name' => 'Ola Nordmann'], ['name' => 'Kari Nordmann']],
			'segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T10:05:00', null, ['seats' => [
				['passenger' => 'Ola Nordmann', 'seat' => '12A'],
				['passenger' => 'Kari Nordmann', 'seat' => '12B'],
			]])],
		]);
		$plan = $this->plan($current, self::email([
			'passengers' => [['name' => 'NORDMANN/KARIMS']],
			'segments' => [self::leg('SK123', 'OSL', 'BRU', null, null, ['seat' => '14C'])],
		]));
		self::assertSame([['field', 'segments.0.seats.1.seat', '12B', '14C']], self::told($plan));
	}

	/** Two travellers, one seat that is nobody's, and an email for each of these in turn. */
	private function seatsAfter(string ...$emails): array {
		$state = self::booking([
			'passengers' => [['name' => 'Ola Nordmann'], ['name' => 'Kari Nordmann']],
			'segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T10:05:00', null, ['seat' => '12A'])],
		]);
		$told = [];
		$applied = [];
		foreach ($emails as $day => $email) {
			[$name, $seat] = explode(' ', $email);
			$sentAt = '2027-03-0' . (string)((int)$day + 1) . 'T10:00:00';
			$plan = $this->plan($state, self::email([
				'passengers' => [['name' => $name . ' Nordmann']],
				'segments' => [['flightNumber' => 'SK123', 'seat' => $seat]],
			]), $sentAt, new FieldAges(self::CREATED, $applied));
			$applied[] = new AppliedUpdate($sentAt, $plan->changes);
			$told[] = self::told($plan);
			$state = $this->planner->apply($state, $plan);
		}
		return [$told, array_column($state->details['segments'][0]['seats'], 'seat', 'passenger'), count($state->details['segments'][0]['seats'])];
	}

	public function testANamedSeatFillsInWhoseSeatItIs(): void {
		[$told, $seats, $count] = $this->seatsAfter('Kari 12B', 'Ola 12A', 'Ola 14C');
		self::assertSame([['field', 'segments.0.seats.0.passenger', null, 'Ola Nordmann']], $told[1]);
		self::assertSame([['field', 'segments.0.seats.0.seat', '12A', '14C']], $told[2]);
		self::assertSame(['Ola Nordmann' => '14C', 'Kari Nordmann' => '12B'], $seats);
		self::assertSame(2, $count);

		// The seat may also still be the leg's own when its traveller is named.
		[, $seats, $count] = $this->seatsAfter('Ola 12A', 'Kari 12B', 'Ola 14C');
		self::assertSame(['Ola Nordmann' => '14C', 'Kari Nordmann' => '12B'], $seats);
		self::assertSame(2, $count);
	}

	public function testASeatForTheOnlyTravellerIsTheLegsSeat(): void {
		$details = self::returnTrip(['seat' => '14C']);
		$details['passengers'] = [['name' => 'Ola Nordmann']];
		$said = ['passengers' => [['name' => 'Ola Nordmann']], 'segments' => [['flightNumber' => 'SK123', 'seat' => '21A']]];
		self::assertSame([['field', 'segments.0.seat', '14C', '21A']], self::told($this->plan(self::booking($details), self::email($said))));
	}

	public function testASeatWithoutANameDoesNotTakeAnotherTravellersPlace(): void {
		$seats = [['seat' => '4D'], ['passenger' => 'Ola Nordmann', 'seat' => '1A']];
		$leg = ['serviceNumber' => '74', 'origin' => 'Gent', 'destination' => 'Brugge', 'departureLocal' => '2027-05-01T08:00:00'];
		$current = self::booking(['passengers' => [['name' => 'Ola Nordmann']], 'segments' => [$leg + ['seats' => [$seats[1]]]]], 'train');
		$plan = $this->plan($current, self::email(['passengers' => [['name' => 'Ola Nordmann']], 'segments' => [$leg + ['seats' => $seats]]]));
		self::assertSame([['field', 'segments.0.seats.1', null, ['seat' => '4D']]], self::told($plan));
	}

	public function testRailSeatsGoByTravellerAndLeg(): void {
		$leg = ['serviceNumber' => 'IC 74', 'origin' => 'Gent', 'destination' => 'Brugge', 'departureLocal' => '2027-05-01T08:00:00'];
		$people = ['passengers' => [['name' => 'Ola Nordmann'], ['name' => 'Kari Nordmann']]];
		$current = self::booking($people + ['segments' => [$leg + ['seats' => [['passenger' => 'Ola Nordmann', 'coach' => '8', 'seat' => '18']]]]], 'train');
		$plan = $this->plan($current, self::email($people + ['segments' => [$leg + ['platform' => '4', 'seats' => [
			['passenger' => 'Ola Nordmann', 'coach' => '9', 'seat' => '18'],
			['passenger' => 'Kari Nordmann', 'coach' => '9', 'seat' => '19'],
		]]]]));
		self::assertEqualsCanonicalizing([
			['field', 'segments.0.platform', null, '4'],
			['field', 'segments.0.seats.0.coach', '8', '9'],
			['field', 'segments.0.seats.1', null, ['passenger' => 'Kari Nordmann', 'coach' => '9', 'seat' => '19']],
		], self::told($plan));
	}

	/* ------------------------------------------------------------- travellers */

	public function testANameIsCorrectedOnTheSameTicketOnly(): void {
		$current = self::booking(['passengers' => [['name' => 'Nordman Ola', 'ticketNumber' => '000 1234567001']]]);
		$same = $this->plan($current, self::email(['passengers' => [['name' => 'Nordmann Ola', 'ticketNumber' => '0001234567001']]]));
		self::assertSame([['field', 'passengers.0.name', 'Nordman Ola', 'Nordmann Ola']], self::told($same));

		// On a new ticket it cannot be told from a second traveller.
		$new = $this->plan($current, self::email(['passengers' => [['name' => 'Nordmann Ola', 'ticketNumber' => '000 1234567009']]]));
		self::assertSame(['add_passenger'], array_column(self::told($new), 0));
	}

	public function testACorrectedNameKeepsItsSeat(): void {
		$leg = ['serviceNumber' => '74', 'origin' => 'Gent', 'destination' => 'Brugge', 'departureLocal' => '2027-05-01T08:00:00'];
		$details = static fn (string $name): array => [
			'passengers' => [['name' => $name, 'ticketNumber' => '1234567'], ['name' => 'Kari Lunde', 'ticketNumber' => '1234568']],
			'segments' => [$leg + ['seats' => [['passenger' => $name, 'seat' => '18'], ['passenger' => 'Kari Lunde', 'seat' => '19']]]],
		];
		$plan = $this->plan(self::booking($details('Nordman Ola'), 'train'), self::email($details('Nordmann Ola')));
		self::assertSame(['passengers.0.name', 'segments.0.seats.0.passenger'], array_column(self::told($plan), 1));
	}

	public function testAReissuedTicketAndAGroupTicket(): void {
		$current = self::booking(['passengers' => [['name' => 'Ola Nordmann', 'ticketNumber' => '111'], ['name' => 'Kari Nordmann', 'ticketNumber' => '111']]]);
		self::assertSame('nothing_new', $this->plan($current, self::email(['passengers' => [
			['name' => 'Kari Nordmann', 'ticketNumber' => '111'], ['name' => 'Ola Nordmann', 'ticketNumber' => '111'],
		]]))->reason);
		self::assertSame(
			[['field', 'passengers.1.ticketNumber', '111', '222']],
			self::told($this->plan($current, self::email(['passengers' => [['name' => 'NORDMANN KARI MS', 'ticketNumber' => '222']]]))),
		);
	}

	public function testPartOfANameIsThatPersonWhenItFitsOne(): void {
		$current = self::booking(['passengers' => [['name' => 'Ola Per Nordmann']]]);
		foreach (['Ola Nordmann', 'O. Nordmann', 'Ola'] as $name) {
			self::assertSame([], $this->plan($current, self::email(['passengers' => [['name' => $name]]]))->changes, $name);
		}
		// "Dear Kari" is nobody on the booking, and too little to add.
		self::assertSame([], $this->plan($current, self::email(['passengers' => [['name' => 'Kari']]]))->changes);
	}

	public function testGuestsAreAddedByName(): void {
		$current = self::booking(['checkIn' => ['local' => '2027-04-10T14:00:00'], 'guests' => [['name' => 'Ola Nordmann']]], 'accommodation');
		$plan = $this->plan($current, self::email(['guests' => [['name' => 'Mr Ola Nordmann'], ['name' => 'Kari Nordmann']]]));
		self::assertSame([['add_passenger', 'guests.1', null, ['name' => 'Kari Nordmann']]], self::told($plan));
	}

	/* ----------------------------------------------------------------- fields */

	public function testTheSameEmailTwiceIsNothingNew(): void {
		foreach (self::fullBookings() as [$type, $details]) {
			$plan = $this->plan(self::booking($details, $type), self::email($details, 'confirmed'));
			self::assertSame([[], [], 'nothing_new'], [$plan->changes, $plan->replaced, $plan->reason], $type);
		}
	}

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function fullBookings(): array {
		$leg = ['carrier' => 'SAS', 'origin' => 'Oslo', 'destination' => 'Nice', 'departureLocal' => '2027-04-10T09:00:00', 'departureTimezone' => 'Europe/Oslo',
			'arrivalLocal' => '2027-04-10T12:10:00', 'arrivalTimezone' => 'Europe/Paris'];
		$passengers = [['name' => 'Ola Nordmann', 'frequentFlyer' => '900000001', 'ticketNumber' => '000 1234567001', 'baggage' => '1 bag 23 kg']];
		$ride = ['retailer' => 'Tickets Inc', 'passengers' => $passengers, 'segments' => [
			$leg + ['serviceNumber' => 'KD-74', 'fareClass' => '2nd Class', 'platform' => '4', 'seats' => [['passenger' => 'Ola Nordmann', 'coach' => '8', 'seat' => '18']]],
		]];
		return [
			'flight' => ['flight', ['passengers' => $passengers, 'segments' => [
				$leg + ['operatingCarrier' => 'CityJet', 'flightNumber' => 'SK123', 'cabinClass' => 'Economy', 'seat' => '12A', 'terminal' => '1', 'gate' => 'B12'],
			]]],
			'train' => ['train', $ride],
			'bus' => ['bus', $ride],
			'car' => ['car_rental', [
				'supplier' => 'Broker', 'rentalCompany' => 'Rental', 'carType' => 'Compact', 'carFeatures' => ['automatic'], 'driver' => ['name' => 'Ola Nordmann'],
				'pickup' => ['location' => 'Nice', 'local' => '2027-04-10T13:00:00', 'timezone' => 'Europe/Paris'],
				'dropoff' => ['location' => 'Nice', 'local' => '2027-04-17T11:00:00', 'timezone' => 'Europe/Paris'],
			]],
			'stay' => ['accommodation', [
				'propertyName' => 'Hotel Sol', 'address' => 'Rue 1', 'roomType' => 'Double', 'board' => 'Breakfast', 'numberOfRooms' => 1,
				'checkIn' => ['local' => '2027-04-10T14:00:00', 'timezone' => 'Europe/Paris'],
				'checkOut' => ['local' => '2027-04-17T11:00:00', 'timezone' => 'Europe/Paris'],
				'guests' => [['name' => 'Ola Nordmann']],
			]],
		];
	}

	/**
	 * Every place in an array, however deep.
	 *
	 * @param array<array-key, mixed> $from
	 * @return list<list<array-key>>
	 */
	private static function everyPath(array $from): array {
		$paths = [];
		foreach ($from as $key => $value) {
			$paths[] = [$key];
			foreach (is_array($value) ? self::everyPath($value) : [] as $deeper) {
				$paths[] = [$key, ...$deeper];
			}
		}
		return $paths;
	}

	/**
	 * @param array<array-key, mixed> $in
	 * @param list<array-key> $path
	 * @return array<array-key, mixed>
	 */
	private static function with(array $in, array $path, mixed $value): array {
		$at = &$in;
		foreach ($path as $key) {
			$at = &$at[$key];
		}
		$at = $value;
		return $in;
	}

	/**
	 * The bug this design exists to keep away: a follow-up that leaves a field out
	 * used to wipe it.
	 *
	 * @param array<string, mixed> $details
	 */
	#[DataProvider('fullBookings')]
	public function testWhatAnEmailLeavesOutIsNeverRemoved(string $type, array $details): void {
		$current = self::booking($details, $type);
		foreach (self::everyPath($details) as $path) {
			foreach ([null, '', []] as $nothing) {
				$plan = $this->plan($current, self::email(self::with($details, $path, $nothing), 'changed', null));
				$where = implode('.', $path);
				self::assertSame([], $plan->changes, $where);
				self::assertSame($details, $this->planner->apply($current, $plan)->details, $where);
			}
		}
	}

	/**
	 * @param array<string, mixed> $details
	 */
	#[DataProvider('fullBookings')]
	public function testAnyFieldThatWasMissingIsFilledIn(string $type, array $details): void {
		foreach (self::everyPath($details) as $path) {
			$isOneValue = !is_array(array_reduce($path, static fn (mixed $at, int|string $key): mixed => $at[$key], $details));
			// An anchor date, or a name, identifies what the rest is about.
			if (!$isOneValue || is_int(end($path)) || in_array(end($path), ['name', 'passenger', 'departureLocal'], true) || str_contains(strtolower((string)end($path)), 'timezone')) {
				continue;
			}
			$plan = $this->plan(self::booking(self::with($details, $path, null), $type), self::email($details), '2020-01-01T00:00:00');
			self::assertSame([implode('.', $path)], array_column(self::told($plan), 1), $type);
		}
	}

	/**
	 * @param array<string, mixed> $details
	 */
	#[DataProvider('fullBookings')]
	public function testMalformedDetailsNeverThrowAndAreLeftAlone(string $type, array $details): void {
		$bad = "\xB1\x31";
		foreach (self::everyPath($details) as $path) {
			foreach ([7, 1.5, true, 'x', $bad, [], [[]], [null, 'x', 7], ['a' => ['b' => 1]], new \stdClass()] as $junk) {
				$junk = $junk instanceof \stdClass ? ['0' => 'x', 'y' => null] : $junk;
				$odd = self::with($details, $path, $junk);
				$this->plan(self::booking($odd, $type), self::email($details));
				$this->plan(self::booking($details, $type), self::email($odd));
				$this->plan(self::booking($odd, $type), self::email($odd, 'cancelled'));
			}
		}
		foreach ([[], ['x'], ['segments' => 'x'], ['segments' => ['a' => 1]], ['segments' => [null, 3, []]]] as $odd) {
			$this->plan(self::booking($odd, $type), self::email($details));
			$this->plan(self::booking($details, $type), self::email($odd));
		}
		self::assertSame(['x' => 1], $this->planner->apply(self::booking(['x' => 1], 'submarine'), $this->plan(self::booking(['x' => 1], 'submarine'), self::email($details)))->details);
	}

	public function testABareDateNeverMovesADepartureToMidnight(): void {
		$current = self::booking(self::returnTrip());
		$same = self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T00:00:00')]]);
		self::assertSame('nothing_new', $this->plan($current, $same)->reason);
		$other = self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-15T00:00:00')]]);
		self::assertSame([['field', 'segments.0.departureLocal', '2027-03-14T10:05:00', '2027-03-15T10:05:00']], self::told($this->plan($current, $other)));
	}

	public function testATimezoneGoesWithItsTimeAndIsNoNewsByItself(): void {
		$current = self::booking(self::returnTrip(['departureTimezone' => 'Europe/Oslo']));
		$said = static fn (string $time, string $zone): ExtractedUpdate => self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', $time, null, ['departureTimezone' => $zone, 'arrivalTimezone' => 'Europe/Brussels'])]]);
		self::assertSame('nothing_new', $this->plan($current, $said('2027-03-14T10:05:00', 'Europe/Paris'))->reason);
		self::assertSame(
			['segments.0.departureLocal', 'segments.0.departureTimezone', 'segments.0.arrivalTimezone'],
			array_column(self::told($this->plan($current, $said('2027-03-14T11:00:00', 'Europe/Paris'))), 1),
		);
	}

	public function testWordingIsNotAChange(): void {
		$details = self::travelDocuments('Ola Nordmann', '000 1234567001', '900000001');
		$details['passengers'][0]['baggage'] = '1 bag 23 kg';
		$details['segments'][0]['origin'] = 'Oslo (OSL)';
		$said = $details;
		$said['passengers'][0]['baggage'] = '1 bag';
		foreach (['OSLO GARDERMOEN', 'OSL', 'Oslo'] as $origin) {
			$said['segments'][0]['origin'] = $origin;
			self::assertSame('nothing_new', $this->plan(self::booking($details), self::email($said))->reason, $origin);
		}
		// Baggage that says more is news.
		self::assertSame([['field', 'passengers.0.baggage', '1 bag', '1 bag 23 kg']], self::told($this->plan(self::booking($said), self::email($details))));
	}

	public function testCarAndStay(): void {
		$car = self::fullBookings()['car'][1];
		$plan = $this->plan(self::booking($car, 'car_rental'), self::email([
			'supplier' => 'Another Broker', 'carType' => 'Estate', 'driver' => ['name' => 'Kari Nordmann'],
			'dropoff' => ['location' => 'Lyon', 'local' => '2027-04-18T11:00:00'],
		]));
		self::assertEqualsCanonicalizing(['carType', 'driver.name', 'dropoff.location', 'dropoff.local'], array_column(self::told($plan), 1));

		$stay = self::fullBookings()['stay'][1];
		$plan = $this->plan(self::booking($stay, 'accommodation'), self::email([
			'propertyName' => 'Sol Nice', 'numberOfRooms' => '2', 'board' => 'Half board', 'checkOut' => ['local' => '2027-04-18T11:00:00'],
		]));
		self::assertEqualsCanonicalizing(['numberOfRooms', 'board', 'checkOut.local'], array_column(self::told($plan), 1));
	}

	public function testAReferenceFillsAnEmptyFieldAndNeverReplacesOne(): void {
		$current = self::booking([]);
		// Already known, under the other name.
		self::assertSame([], $this->plan($current, self::email([], 'changed', null, 'k7q-x2m'))->changes);
		self::assertSame([['field', 'confirmationNumber', null, 'ABC1234']], self::told($this->plan($current, self::email([], 'changed', 'ABC1234'))));

		$full = new BookingState('flight', 'active', 'SAS', 'K7QX2M', 'ABC1234', []);
		$plan = $this->plan($full, self::email([], 'changed', 'K7QX2M', 'ZZZ9999'));
		self::assertSame([], $plan->changes);
		self::assertSame(['This email also gives ZZZ9999'], $plan->notes);
	}

	/* ------------------------------------------------------------------- legs */

	public function testRetimingOneLegLeavesTheOtherAlone(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [self::leg('124', 'BRU', 'OSL', '2027-03-20T19:30:00', '2027-03-20T21:35:00')]]));
		self::assertSame([
			['field', 'segments.1.departureLocal', '2027-03-20T18:00:00', '2027-03-20T19:30:00'],
			['field', 'segments.1.arrivalLocal', '2027-03-20T20:05:00', '2027-03-20T21:35:00'],
		], self::told($plan));
	}

	public function testASeatEmailNeedsOnlyTheFlightNumber(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [['flightNumber' => 'SK 124', 'seat' => '14C']]]));
		self::assertSame([['field', 'segments.1.seat', null, '14C']], self::told($plan));
	}

	public function testAnUndatedLegThatMatchesNothingIsNeverAdded(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [['flightNumber' => 'SK999', 'seat' => '14C']]]));
		self::assertSame([], $plan->changes);
		self::assertTrue($plan->legsNotPlaced);
	}

	public function testALegThatIsOnlyADateIsNotAdded(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [['departureLocal' => '2027-03-16T09:00:00']]]));
		self::assertSame([], $plan->changes);
		self::assertTrue($plan->legsNotPlaced);
	}

	public function testAChangedDestinationIsAFieldOfThatLeg(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [self::leg('SK123', 'OSL', 'CRL', '2027-03-14T10:05:00')]]));
		self::assertSame([['field', 'segments.0.destination', 'BRU', 'CRL']], self::told($plan));
	}

	public function testAMovedLegWithoutAServiceNumberKeepsIts(): void {
		$plan = $this->plan(self::booking(self::returnTrip(['seat' => '4A'])), self::email(['segments' => [
			['origin' => 'OSL', 'destination' => 'BRU', 'departureLocal' => '2027-03-15T10:05:00'],
		]]));
		self::assertSame([['field', 'segments.0.departureLocal', '2027-03-14T10:05:00', '2027-03-15T10:05:00']], self::told($plan));
	}

	public function testACancelledLegDoesNotTakeOverTheServiceThatRunsInstead(): void {
		$current = self::booking(self::returnTrip(['seat' => '4A', 'cancelled' => true]));
		foreach ([
			'another number, the same day' => self::leg('SK125', 'OSL', 'BRU', '2027-03-14T15:00:00'),
			'no number, the next day' => ['origin' => 'OSL', 'destination' => 'BRU', 'departureLocal' => '2027-03-15T10:05:00'],
		] as $case => $new) {
			$plan = $this->plan($current, self::email(['segments' => [$new]]));
			self::assertSame([['replace_legs', 'segments.0-0', [$current->details['segments'][0]], [$new]]], self::told($plan), $case);
			$legs = $this->planner->apply($current, $plan)->details['segments'];
			self::assertCount(2, $legs, $case);
			self::assertArrayNotHasKey('cancelled', $legs[0], $case);

			// From before the cancellation, it is what was cancelled.
			$cancel = new UpdateChange('cancel_leg', 'segments.0.cancelled', null, true);
			$ages = new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_3, [$cancel])]);
			self::assertSame('replaced', $this->plan($current, self::email(['segments' => [$new]]), self::MARCH_1, $ages)->reason, $case);
		}
		// The same service is still the cancelled one, whatever the email says of it.
		$same = $this->plan($current, self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-15T10:05:00')]]));
		self::assertSame(['segments.0.departureLocal'], array_column(self::told($same), 1));
	}

	public function testARenumberedLegThatIsNotCancelledIsStillThatLeg(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [self::leg('SK125', 'OSL', 'BRU', '2027-03-14T10:05:00')]]));
		self::assertSame([['field', 'segments.0.flightNumber', 'SK123', 'SK125']], self::told($plan));
	}

	public function testARerouteReplacesOnlyTheLegsItRunsInsteadOf(): void {
		$current = self::booking(self::returnTrip(['seat' => '4A']));
		// Arriving a day later: dates are no condition.
		$new = [
			self::leg('SK234', 'OSL', 'CPH', '2027-03-14T20:00:00', '2027-03-14T21:10:00'),
			self::leg('SK345', 'CPH', 'BRU', '2027-03-15T08:00:00', '2027-03-15T09:30:00'),
		];
		$plan = $this->plan($current, self::email(['segments' => $new]));
		self::assertSame([['replace_legs', 'segments.0-0', [$current->details['segments'][0]], $new]], self::told($plan));
		self::assertSame(['SK234', 'SK345', 'SK124'], self::numbers($this->planner->apply($current, $plan)));
	}

	public function testAnOutwardAndAReturnBothReroutedAreTwoBlocks(): void {
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, self::email(['segments' => [
			self::leg('SK234', 'OSL', 'CPH', '2027-03-14T08:00:00'),
			self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00'),
			self::leg('KL456', 'BRU', 'AMS', '2027-03-20T15:00:00'),
			self::leg('KL567', 'AMS', 'OSL', '2027-03-20T18:00:00'),
		]]));
		self::assertEqualsCanonicalizing(['segments.0-0', 'segments.1-1'], array_column(self::told($plan), 1));
		self::assertSame(['SK234', 'SK345', 'KL456', 'KL567'], self::numbers($this->planner->apply($current, $plan)));
	}

	public function testTwoLegsBecomeOne(): void {
		$current = self::booking(['segments' => [
			self::leg('SK234', 'OSL', 'CPH', '2027-03-14T08:00:00'),
			self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00', null, ['cancelled' => true]),
			self::leg('SK124', 'BRU', 'OSL', '2027-03-20T18:00:00'),
		]]);
		$plan = $this->plan($current, self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T10:05:00')]]));
		self::assertSame(['SK123', 'SK124'], self::numbers($this->planner->apply($current, $plan)));
	}

	public function testOfTwoJourneysWithTheSameEndsTheNearerIsRerouted(): void {
		$current = self::booking(['segments' => [
			self::leg('SK123', 'OSL', 'BRU', '2027-03-14T10:05:00'),
			self::leg('SK125', 'OSL', 'BRU', '2027-05-14T10:05:00'),
		]]);
		$plan = $this->plan($current, self::email(['segments' => [
			self::leg('SK234', 'OSL', 'CPH', '2027-05-15T08:00:00'),
			self::leg('SK345', 'CPH', 'BRU', '2027-05-15T11:00:00'),
		]]));
		self::assertSame(['SK123', 'SK234', 'SK345'], self::numbers($this->planner->apply($current, $plan)));
	}

	public function testTheFirstNewLegMayKeepTheOldFlightNumber(): void {
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, self::email(['segments' => [
			self::leg('SK123', 'OSL', 'CPH', '2027-03-14T10:05:00'),
			self::leg('SK345', 'CPH', 'BRU', '2027-03-14T13:00:00'),
		]]));
		self::assertSame(['replace_legs'], array_column(self::told($plan), 0));
	}

	public function testAnAddedLegGoesWhereItsDepartureBelongs(): void {
		$current = self::booking(self::returnTrip(['seat' => '4A']));
		$plan = $this->plan($current, self::email(['segments' => [
			self::leg('SK500', 'BRU', 'NCE', '2027-03-16T09:00:00'),
			self::leg('SK124', 'BRU', 'OSL', '2027-03-20T19:00:00'),
		]]));
		self::assertSame(['field', 'add_leg', 'order_legs'], array_column(self::told($plan), 0));
		$after = $this->planner->apply($current, $plan);
		self::assertSame(['SK123', 'SK500', 'SK124'], self::numbers($after));
		self::assertSame('2027-03-20T19:00:00', $after->details['segments'][2]['departureLocal']);
	}

	public function testALegThatOvertakesAnotherIsPutInOrder(): void {
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-25T10:05:00')]]));
		self::assertSame(['SK124', 'SK123'], self::numbers($this->planner->apply($current, $plan)));
	}

	public function testSeveralEntriesMakeOnePlan(): void {
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, [
			self::email(['segments' => [
				self::leg('SK234', 'OSL', 'CPH', '2027-03-14T08:00:00'),
				self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00'),
			]]),
			self::email(['segments' => [
				self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00', null, ['gate' => 'B4']),
				self::leg('SK124', 'BRU', 'OSL', '2027-03-20T18:30:00'),
			]]),
		]);
		// Every path is one of the booking as it was, whatever the first entry did.
		self::assertEqualsCanonicalizing(['segments.0-0', 'segments.1.departureLocal'], array_column(self::told($plan), 1));
		self::assertSame('B4', $this->planner->apply($current, $plan)->details['segments'][1]['gate']);
	}

	/* ----------------------------------------------------------- cancellation */

	public function testCancellingWithoutDates(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email([], 'cancelled'));
		self::assertSame([['cancel_booking', 'status', 'active', 'cancelled']], self::told($plan));
		self::assertSame([], $plan->notes);
	}

	public function testAWholeCancellationThatNamesFewerLegsSaysSo(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00')]], 'cancelled'));
		self::assertSame(['cancel_booking'], array_column(self::told($plan), 0));
		self::assertSame(['The email mentions only 1 of 2 legs'], $plan->notes);
	}

	public function testCancellingOneLegAndThenTheLastOne(): void {
		$one = ['segments' => [['flightNumber' => 'SK123', 'cancelled' => true, 'departureLocal' => '2027-03-14T11:00:00']]];
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, self::email($one));
		self::assertSame([['cancel_leg', 'segments.0.cancelled', null, true]], self::told($plan));

		$after = $this->planner->apply($current, $plan);
		self::assertSame('active', $after->status);
		$last = $this->plan($after, self::email(['segments' => [['flightNumber' => 'SK124', 'cancelled' => true]]]));
		self::assertSame([['cancel_booking', 'status', 'active', 'cancelled']], self::told($last));
	}

	public function testCancellingEveryLegIsCancellingTheBooking(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), self::email(['segments' => [
			['flightNumber' => 'SK123', 'cancelled' => true], ['flightNumber' => 'SK124', 'cancelled' => true],
		]]));
		self::assertSame(['cancel_booking'], array_column(self::told($plan), 0));
	}

	public function testACancelledEntryAmongOthersIsAboutItsOwnLegs(): void {
		$plan = $this->plan(self::booking(self::returnTrip()), [
			self::email(['segments' => [['flightNumber' => 'SK123']]], 'cancelled'),
			self::email(['segments' => [self::leg('SK124', 'BRU', 'OSL', '2027-03-20T19:00:00')]]),
		]);
		self::assertSame(['segments.0.cancelled', 'segments.1.departureLocal'], array_column(self::told($plan), 1));
	}

	public function testNothingReinstatesWhatIsCancelled(): void {
		$details = self::returnTrip(['cancelled' => true]);
		foreach (['active', 'cancelled'] as $status) {
			$plan = $this->plan(self::booking($details, 'flight', $status), self::email(self::returnTrip(), 'confirmed'));
			self::assertSame('nothing_new', $plan->reason);
		}
		self::assertSame('nothing_new', $this->plan(self::booking($details, 'flight', 'cancelled'), self::email([], 'cancelled'))->reason);
	}

	/* ------------------------------------------------- the latest sent wins */

	/** @return array{ExtractedUpdate, ExtractedUpdate} an email of 1 March and one of 3 March */
	private static function outOfOrder(): array {
		return [
			self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00', null, ['seat' => '21A'])]]),
			self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T12:00:00')]]),
		];
	}

	public function testTheOrderOfApplyingDoesNotMatter(): void {
		$current = self::booking(self::returnTrip());
		[$a, $b] = self::outOfOrder();

		$first = $this->plan($current, $a);
		$between = $this->planner->apply($current, $first);
		$second = $this->plan($between, $b, self::MARCH_3, new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_1, $first->changes)]));
		$aThenB = $this->planner->apply($between, $second);

		$first = $this->plan($current, $b, self::MARCH_3);
		$between = $this->planner->apply($current, $first);
		$ages = new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_3, $first->changes)]);
		$second = $this->plan($between, $a, self::MARCH_1, $ages);
		$bThenA = $this->planner->apply($between, $second);

		self::assertSame(self::comparable($aThenB), self::comparable($bThenA));
		self::assertSame(['2027-03-14T12:00:00', '21A'], [$bThenA->details['segments'][0]['departureLocal'], $bThenA->details['segments'][0]['seat']]);
		self::assertSame([['field', 'segments.0.seat', null, '21A']], self::told($second));
		self::assertEquals(
			[new UpdateChange('field', 'segments.0.departureLocal', '2027-03-14T12:00:00', '2027-03-14T11:00:00', self::MARCH_3)],
			$second->replaced,
		);

		$onlyTheTime = self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00')]]);
		self::assertSame('replaced', $this->plan($between, $onlyTheTime, self::MARCH_1, $ages)->reason);
	}

	public function testAnOriginalReadAfterItsFollowUpOnlyFillsIn(): void {
		$current = self::booking(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T12:00:00')]]);
		$plan = $this->plan($current, self::email(self::returnTrip(['cabinClass' => 'Economy']), 'confirmed'), self::MARCH_1, new FieldAges(self::MARCH_3));
		self::assertSame(['segments.0.arrivalLocal', 'segments.0.cabinClass', 'segments.1'], array_column(self::told($plan), 1));
		self::assertSame(['segments.0.departureLocal'], array_map(static fn (UpdateChange $c): string => $c->path, $plan->replaced));
	}

	public function testAnOldConfirmationDoesNotUndoAReroute(): void {
		$current = self::booking(self::returnTrip());
		$reroute = $this->plan($current, self::email(['segments' => [
			self::leg('SK234', 'OSL', 'CPH', '2027-03-14T08:00:00'), self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00'),
		]]), self::MARCH_3);
		$ages = new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_3, $reroute->changes)]);
		$after = $this->planner->apply($current, $reroute);
		$plan = $this->plan($after, self::email(self::returnTrip(), 'confirmed'), self::MARCH_1, $ages);
		self::assertSame([[], 'replaced'], [$plan->changes, $plan->reason]);

		// The return was not in the reroute, so the older email may still move it.
		$return = self::email(['segments' => [self::leg('SK124', 'BRU', 'OSL', '2027-03-20T19:00:00')]]);
		self::assertSame(['segments.2.departureLocal'], array_column(self::told($this->plan($after, $return, self::MARCH_1, $ages)), 1));

		// Nor may it bring back a leg, now that a newer email settled which there are.
		$old = self::email(['segments' => [self::leg('SK600', 'BRU', 'NCE', '2027-03-15T09:00:00')]]);
		self::assertSame('replaced', $this->plan($after, $old, self::MARCH_1, $ages)->reason);
	}

	public function testNothingFromBeforeACancellationIsATask(): void {
		$current = self::booking(self::returnTrip());
		$cancel = $this->plan($current, self::email([], 'cancelled'), self::MARCH_3);
		$ages = new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_3, $cancel->changes)]);
		$after = $this->planner->apply($current, $cancel);
		$plan = $this->plan($after, self::email(['passengers' => [['name' => 'Kari Nordmann']], 'segments' => [
			self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00', null, ['seat' => '21A']),
		]]), self::MARCH_1, $ages);
		self::assertSame('replaced', $plan->reason);
		self::assertCount(3, $plan->replaced);
	}

	public function testAnOldRetimingOfACancelledLegIsReplaced(): void {
		$current = self::booking(self::returnTrip());
		$cancel = $this->plan($current, self::email(['segments' => [['flightNumber' => 'SK123', 'cancelled' => true]]]), self::MARCH_3);
		$ages = new FieldAges(self::CREATED, [new AppliedUpdate(self::MARCH_3, $cancel->changes)]);
		$retimed = self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00')]]);
		self::assertSame('replaced', $this->plan($this->planner->apply($current, $cancel), $retimed, self::MARCH_1, $ages)->reason);
	}

	public function testEqualAndUnknownDatesReplaceNothing(): void {
		$current = self::booking(self::returnTrip());
		$email = self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00')]]);
		foreach ([[self::MARCH_1, self::MARCH_1], [null, self::MARCH_1], [self::MARCH_1, null]] as [$sentAt, $created]) {
			self::assertCount(1, $this->plan($current, $email, $sentAt, new FieldAges($created))->changes);
		}
	}

	/* ------------------------------------------------------------------- undo */

	public function testUpdatesCanBeTakenBackOneAfterTheOther(): void {
		$start = self::booking(self::returnTrip());
		$reroute = $this->plan($start, self::email(['segments' => [
			self::leg('SK234', 'OSL', 'CPH', '2027-03-14T08:00:00', null, ['seat' => null]),
			self::leg('SK345', 'CPH', 'BRU', '2027-03-14T11:00:00'),
		]]));
		$rerouted = $this->planner->apply($start, $reroute);
		$seat = $this->plan($rerouted, self::email(['segments' => [['flightNumber' => 'SK234', 'seat' => '4A']]]));
		$back = $this->planner->undo($this->planner->apply($rerouted, $seat), $seat->changes);
		self::assertNotNull($back);
		$back = $this->planner->undo($back, $reroute->changes);
		self::assertNotNull($back);
		self::assertSame(self::comparable($start), self::comparable($back));
	}

	public function testUndoRefusesWhatHasChangedSince(): void {
		$current = self::booking(self::returnTrip());
		$plan = $this->plan($current, self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', '2027-03-14T11:00:00')]], 'changed', 'ABC1234'));
		self::assertCount(2, $plan->changes);
		$after = $this->planner->apply($current, $plan);
		$edited = new BookingState($after->type, $after->status, $after->provider, $after->bookingReference, 'EDITED1', $after->details);
		self::assertNull($this->planner->undo($edited, $plan->changes));
		// Never applied at all.
		self::assertNull($this->planner->undo($current, $plan->changes));
	}

	public function testUndoRefusesChangesNobodyCouldHaveMade(): void {
		$current = self::booking(self::returnTrip());
		foreach ([
			new UpdateChange('replace_legs', 'segments.4-9', [], []),
			new UpdateChange('replace_legs', 'nonsense', [[]], [[]]),
			new UpdateChange('replace_legs', 'segments.7-7', [[]], [['flightNumber' => 'SK1']]),
			new UpdateChange('add_leg', 'segments.9', null, ['flightNumber' => 'SK1']),
			new UpdateChange('order_legs', 'segments', null, [0, 0]),
			new UpdateChange('order_legs', 'segments', null, [2, 1, 0]),
		] as $change) {
			self::assertNull($this->planner->undo($current, [$change]), $change->path);
		}
		self::assertNull(UpdateChange::fromJson(['kind' => 'nope', 'path' => 'x']));
		self::assertNull(UpdateChange::fromJson('x'));
	}

	public function testTheTokenFollowsTheChanges(): void {
		$current = self::booking(self::returnTrip());
		$at = fn (string $time): string => $this->plan($current, self::email(['segments' => [self::leg('SK123', 'OSL', 'BRU', $time)]]))->token;
		self::assertSame($at('2027-03-14T11:00:00'), $at('2027-03-14T11:00:00'));
		self::assertNotSame($at('2027-03-14T11:00:00'), $at('2027-03-14T12:00:00'));
	}

	/** Observed: a direct flight rebooked over two airports, its end spelt in another way. */
	public function testARebookingReplacesAFlightWhoseAirportIsSpeltDifferently(): void {
		$plan = $this->plan(
			self::booking(['segments' => [self::leg('SK 4745', 'Oslo Gardermoen', 'Brussels BRU', '2027-05-25T18:35:00')]]),
			self::email(['segments' => [
				self::leg('SK0459', 'Oslo (OSL)', 'Copenhagen (CPH)', '2027-05-25T16:00:00'),
				self::leg('SK1761', 'Copenhagen (CPH)', 'Prague (PRG)', '2027-05-25T18:55:00'),
				self::leg('SN2814', 'Prague (PRG)', 'Zaventem (BRU)', '2027-05-25T21:15:00'),
			]]),
		);

		self::assertSame([UpdateChange::REPLACE_LEGS], array_map(static fn (UpdateChange $c): string => $c->kind, $plan->changes));
	}
}
