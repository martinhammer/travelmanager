<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Service\Dto\BookingState;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\UpdateChange;
use OCA\TravelManager\Service\Dto\UpdatePlan;

/**
 * Works out what a later email changes on a booking, and makes or takes back
 * those changes. **Pure**: no OCP types, no database, no clock.
 *
 * Three rules everything here follows from, because an extraction is a full
 * replacement and not a patch, and writing it as one once wiped every field a
 * follow-up left out:
 *
 * - a missing field means unknown, never removed;
 * - a change to one leg changes only that leg;
 * - passengers are added, never removed.
 *
 * Both sides are loose JSON from a model. What cannot be read is left alone, and
 * nothing throws. The rules are explained in docs/follow-up-emails-spec.md §5.
 *
 * @psalm-suppress MixedAssignment the details are loose JSON, checked where they are used
 */
final class UpdatePlanner {
	private const JOURNEYS = ['flight', 'train', 'bus'];

	/* How a value is compared. FILL never replaces one: senders word these fields
	   differently from one email to the next. */
	private const FILL = 'fill';
	private const TEXT = 'text';
	private const PLACE = 'place';
	private const NAME = 'name';
	private const SERVICE = 'service';
	private const CODE = 'code';

	private const LEG_FIELDS = [
		'carrier' => self::FILL,
		'operatingCarrier' => self::FILL,
		'origin' => self::PLACE,
		'destination' => self::PLACE,
		'cabinClass' => self::TEXT,
		'fareClass' => self::TEXT,
		'terminal' => self::CODE,
		'gate' => self::CODE,
		'platform' => self::CODE,
	];

	public function __construct(
		private BookingMatcher $matcher,
	) {
	}

	/**
	 * @param list<ExtractedUpdate> $entries what the email said about this booking
	 * @param string|null $sentAt when it was sent, `Y-m-d\TH:i:s`
	 */
	public function plan(BookingState $current, array $entries, ?string $sentAt, FieldAges $ages): UpdatePlan {
		$draft = new UpdateDraft($current, $sentAt, $ages);
		foreach ($entries as $entry) {
			$this->planEntry($draft, $entry, count($entries) > 1);
		}
		$this->settleCancellation($draft);
		return new UpdatePlan($draft->changes(), $draft->replaced, array_values(array_unique($draft->notes)), $draft->legsNotPlaced);
	}

	/**
	 * Make a plan's changes. The plan has to be one for this very state.
	 */
	public function apply(BookingState $current, UpdatePlan $plan): BookingState {
		$header = self::header($current);
		$details = $current->details;
		foreach ($plan->changes as $change) {
			if (self::isLegMove($change)) {
				continue;
			}
			if (array_key_exists($change->path, $header)) {
				$header[$change->path] = UpdateDraft::text($change->after);
			} else {
				$details = self::write($details, explode('.', $change->path), $change->after);
			}
		}
		$layout = LegLayout::of($plan->changes);
		if ($layout !== null && self::movesLegs($plan->changes)) {
			$legs = $details['segments'] ?? [];
			$details['segments'] = $layout->apply(is_array($legs) ? array_values($legs) : []);
		}
		return self::state($current->type, $header, $details);
	}

	/**
	 * Take applied changes back.
	 *
	 * What was missing before is missing again. Whether it had been null, empty or
	 * not there at all is not kept, as nothing reads those differently.
	 *
	 * @param list<UpdateChange> $changes
	 * @return BookingState|null null when the booking no longer holds what they set
	 */
	public function undo(BookingState $current, array $changes): ?BookingState {
		$layout = LegLayout::of($changes);
		if ($layout === null) {
			return null;
		}
		$header = self::header($current);
		$details = $current->details;
		if (self::movesLegs($changes)) {
			$legs = $details['segments'] ?? null;
			$legs = is_array($legs) && array_is_list($legs) ? $layout->revert($legs) : null;
			if ($legs === null) {
				return null;
			}
			$details['segments'] = $legs;
		}
		// Last first, so that what was added to a list comes off its end.
		foreach (array_reverse($changes) as $change) {
			if (self::isLegMove($change)) {
				continue;
			}
			if (array_key_exists($change->path, $header)) {
				if ($header[$change->path] !== $change->after) {
					return null;
				}
				$header[$change->path] = UpdateDraft::text($change->before);
				continue;
			}
			$path = explode('.', $change->path);
			if (!LegLayout::same(self::read($details, $path), $change->after)) {
				return null;
			}
			$details = self::write($details, $path, $change->before);
		}
		return $header['status'] === null ? null : self::state($current->type, $header, $details);
	}

	/* --------------------------------------------------------------- one entry */

	private function planEntry(UpdateDraft $draft, ExtractedUpdate $entry, bool $severalEntries): void {
		$isJourney = in_array($draft->before->type, self::JOURNEYS, true);
		$legs = $isJourney ? self::records($entry->details['segments'] ?? null) : [];

		if ($entry->status === 'cancelled') {
			if ($severalEntries && $legs !== []) {
				// The email has more to say about the booking, so this entry is about
				// its own legs only.
				$this->planLegs($draft, array_map(static fn (array $leg): array => ['cancelled' => true] + $leg, $legs), null);
				return;
			}
			$this->cancelBooking($draft);
			$known = count($draft->legs);
			if ($legs !== [] && count($legs) < $known) {
				$draft->notes[] = 'The email mentions only ' . (string)count($legs) . ' of ' . (string)$known . ' legs';
			}
			return;
		}

		$this->planHeader($draft, $entry);
		switch ($draft->before->type) {
			case 'flight':
			case 'train':
			case 'bus':
				$draft->details = $this->compare($draft, $draft->details, $entry->details, 'retailer', self::FILL, '');
				$traveller = $this->planPeople($draft, $entry->details, 'passengers');
				$this->planLegs($draft, $legs, $traveller);
				break;
			case 'car_rental':
				$this->planCarRental($draft, $entry->details);
				break;
			case 'accommodation':
				$this->planAccommodation($draft, $entry->details);
				break;
		}
	}

	private function cancelBooking(UpdateDraft $draft): void {
		if ($draft->status !== 'cancelled'
			&& $draft->allows(UpdateChange::CANCEL_BOOKING, 'status', $draft->status, 'cancelled', $draft->ages->of('status'))) {
			$draft->status = 'cancelled';
		}
	}

	/** Cancelling the last leg standing is cancelling the booking. */
	private function settleCancellation(UpdateDraft $draft): void {
		$original = self::records($draft->before->details['segments'] ?? null);
		$cancelledNow = [];
		foreach ($draft->legs as $i => $slot) {
			if (!is_array($slot['leg']) || ($slot['leg']['cancelled'] ?? null) !== true) {
				return;
			}
			if ($slot['from'] !== null && ($original[$slot['from']]['cancelled'] ?? null) !== true) {
				$cancelledNow[] = $i;
			}
		}
		if ($cancelledNow === []) {
			return;
		}
		foreach ($cancelledNow as $i) {
			$leg = $draft->legs[$i]['leg'];
			if (is_array($leg)) {
				unset($leg['cancelled']);
				$draft->setLeg($i, $leg);
			}
		}
		$this->cancelBooking($draft);
	}

	private function planHeader(UpdateDraft $draft, ExtractedUpdate $entry): void {
		$provider = UpdateDraft::text($entry->provider);
		if (UpdateDraft::text($draft->provider) === null && $provider !== null
			&& $draft->allows(UpdateChange::FIELD, 'provider', null, $provider, null)) {
			$draft->provider = $provider;
		}

		// The two fields hold one kind of thing, and senders swap them, so a number
		// is new only when it is in neither.
		foreach (['bookingReference' => $entry->bookingReference, 'confirmationNumber' => $entry->confirmationNumber] as $own => $number) {
			$number = UpdateDraft::text($number);
			$normalized = $this->matcher->identifierSet($number);
			if ($number === null || $normalized === []
				|| array_intersect($normalized, $this->matcher->identifierSet($draft->bookingReference, $draft->confirmationNumber)) !== []) {
				continue;
			}
			$free = array_values(array_filter(
				[$own, $own === 'bookingReference' ? 'confirmationNumber' : 'bookingReference'],
				static fn (string $field): bool => UpdateDraft::text($field === 'bookingReference' ? $draft->bookingReference : $draft->confirmationNumber) === null,
			));
			if ($free === []) {
				$draft->notes[] = 'This email also gives ' . $number;
			} elseif ($draft->allows(UpdateChange::FIELD, $free[0], null, $number, null)) {
				if ($free[0] === 'bookingReference') {
					$draft->bookingReference = $number;
				} else {
					$draft->confirmationNumber = $number;
				}
			}
		}
	}

	/* -------------------------------------------------------- cars and hotels */

	/**
	 * @param array<array-key, mixed> $said
	 */
	private function planCarRental(UpdateDraft $draft, array $said): void {
		foreach (['supplier' => self::FILL, 'rentalCompany' => self::FILL, 'carType' => self::TEXT] as $key => $how) {
			$draft->details = $this->compare($draft, $draft->details, $said, $key, $how, '');
		}
		$features = $said['carFeatures'] ?? null;
		if (in_array($draft->details['carFeatures'] ?? null, [null, []], true) && is_array($features) && $features !== []) {
			$features = array_values(array_filter($features, 'is_string'));
			if ($features !== [] && $draft->allows(UpdateChange::FIELD, 'carFeatures', null, $features, null)) {
				$draft->details['carFeatures'] = $features;
			}
		}
		$this->planPart($draft, $said, 'driver', fn (array $now, array $new): array => $this->compare($draft, $now, $new, 'name', self::NAME, 'driver.'));
		foreach (['pickup', 'dropoff'] as $end) {
			$this->planPart($draft, $said, $end, fn (array $now, array $new): array => $this->compareTime(
				$draft,
				$this->compare($draft, $now, $new, 'location', self::PLACE, $end . '.'),
				$new,
				'local',
				'timezone',
				$end . '.',
			));
		}
	}

	/**
	 * @param array<array-key, mixed> $said
	 */
	private function planAccommodation(UpdateDraft $draft, array $said): void {
		foreach (['propertyName' => self::FILL, 'address' => self::FILL, 'roomType' => self::TEXT, 'board' => self::TEXT] as $key => $how) {
			$draft->details = $this->compare($draft, $draft->details, $said, $key, $how, '');
		}
		foreach (['checkIn', 'checkOut'] as $end) {
			$this->planPart($draft, $said, $end, fn (array $now, array $new): array => $this->compareTime($draft, $now, $new, 'local', 'timezone', $end . '.'));
		}
		$rooms = UpdateDraft::text($said['numberOfRooms'] ?? null);
		$current = $draft->details['numberOfRooms'] ?? null;
		if ($rooms !== null && ctype_digit($rooms) && (int)$rooms > 0 && UpdateDraft::text($current) !== (string)(int)$rooms
			&& $draft->allows(UpdateChange::FIELD, 'numberOfRooms', $current, (int)$rooms, $current === null ? null : $draft->ages->of('numberOfRooms'))) {
			$draft->details['numberOfRooms'] = (int)$rooms;
		}
		$this->planPeople($draft, $said, 'guests');
	}

	/**
	 * @param array<array-key, mixed> $said
	 * @param \Closure(array<array-key, mixed>, array<array-key, mixed>): array<array-key, mixed> $plan
	 */
	private function planPart(UpdateDraft $draft, array $said, string $key, \Closure $plan): void {
		$now = $draft->details[$key] ?? [];
		$new = $said[$key] ?? null;
		if (!is_array($now) || !is_array($new)) {
			return;
		}
		$planned = $plan($now, $new);
		if ($planned !== []) {
			$draft->details[$key] = $planned;
		}
	}

	/* ------------------------------------------------------------------ people */

	/**
	 * @param array<array-key, mixed> $said
	 * @param 'passengers'|'guests' $list
	 * @return string|null the one traveller the email names, if it names just one
	 */
	private function planPeople(UpdateDraft $draft, array $said, string $list): ?string {
		$incoming = self::records($said[$list] ?? null);
		$named = array_values(array_filter($incoming, static fn (array $person): bool => UpdateDraft::text($person['name'] ?? null) !== null));
		$only = count($named) === 1 ? UpdateDraft::text($named[0]['name'] ?? null) : null;

		$people = $draft->details[$list] ?? [];
		if (!is_array($people) || !array_is_list($people)) {
			return $only;
		}
		$count = count(self::records($draft->before->details[$list] ?? null, true));
		foreach ($this->pairPeople($people, $incoming) as $i => $match) {
			$person = $incoming[$i];
			$name = UpdateDraft::text($person['name'] ?? null);
			if ($match === null) {
				if ($name === null || UpdateComparison::nameLength($name) < 2) {
					continue;
				}
				$record = ['name' => $name];
				foreach ($list === 'guests' ? [] : ['ticketNumber', 'baggage', 'frequentFlyer'] as $key) {
					$value = UpdateDraft::text($person[$key] ?? null);
					if ($value !== null) {
						$record[$key] = $value;
					}
				}
				if ($draft->allows(UpdateChange::ADD_PASSENGER, $list . '.' . (string)count($people), null, $record, null)) {
					$people[] = $record;
				}
				continue;
			}
			$now = $people[$match['person']] ?? null;
			if (!is_array($now)) {
				continue;
			}
			$path = $match['person'] < $count ? $list . '.' . (string)$match['person'] . '.' : null;
			if ($match['sameTicket']) {
				$old = UpdateDraft::text($now['name'] ?? null);
				$now = $this->compare($draft, $now, $person, 'name', self::NAME, $path);
				$corrected = UpdateDraft::text($now['name'] ?? null);
				if ($old !== null && $corrected !== null && $corrected !== $old) {
					$this->renameSeats($draft, $old, $corrected);
				}
			}
			$known = UpdateDraft::text($now['name'] ?? null);
			if ($name !== null && $known !== null) {
				$draft->names[] = ['said' => $name, 'known' => $known];
			}
			if ($list === 'passengers') {
				foreach (['ticketNumber' => self::CODE, 'baggage' => self::TEXT, 'frequentFlyer' => self::CODE] as $key => $how) {
					$now = $this->compare($draft, $now, $person, $key, $how, $path);
				}
			}
			$people[$match['person']] = $now;
		}
		if ($people !== []) {
			$draft->details[$list] = array_values($people);
		}
		return $this->knownAs($draft, $only);
	}

	/**
	 * Who on the booking each person in the email is, by ticket, then by name, then
	 * by part of a name.
	 *
	 * @param list<mixed> $people
	 * @param list<array<array-key, mixed>> $incoming
	 * @return array<int, array{person: int, sameTicket: bool}|null> for every incoming person
	 */
	private function pairPeople(array $people, array $incoming): array {
		$pairs = array_fill_keys(array_keys($incoming), null);
		$taken = [];
		$name = static fn (mixed $person): ?string => is_array($person) ? UpdateDraft::text($person['name'] ?? null) : null;
		$ticket = static fn (mixed $person): ?string => is_array($person) ? UpdateComparison::ticket(UpdateDraft::text($person['ticketNumber'] ?? null)) : null;
		$sameTicket = static fn (mixed $a, array $b): bool => $ticket($a) !== null && $ticket($a) === $ticket($b);
		$sameName = static fn (mixed $a, array $b): bool => UpdateComparison::sameName($name($a) ?? '', $name($b) ?? '');
		$steps = [
			// Both first: a ticket for a group is one number under several names.
			static fn (mixed $a, array $b): bool => $sameTicket($a, $b) && $sameName($a, $b),
			$sameTicket,
			$sameName,
			static function (mixed $a, array $b) use ($people, $name, $ticket): bool {
				$fits = array_filter($people, static fn (mixed $person): bool => UpdateComparison::nameContains($name($person) ?? '', $name($b) ?? ''));
				return count($fits) === 1 && reset($fits) === $a && ($ticket($a) === null || $ticket($b) === null);
			},
		];
		foreach ($steps as $fits) {
			foreach ($incoming as $i => $person) {
				foreach ($people as $p => $candidate) {
					if ($pairs[$i] === null && !isset($taken[$p]) && $fits($candidate, $person)) {
						$pairs[$i] = ['person' => $p, 'sameTicket' => $sameTicket($candidate, $person)];
						$taken[$p] = true;
					}
				}
			}
		}
		return $pairs;
	}

	/* -------------------------------------------------------------------- legs */

	/**
	 * @param list<array<array-key, mixed>> $incoming
	 * @param string|null $traveller the one traveller the email names, if just one
	 */
	private function planLegs(UpdateDraft $draft, array $incoming, ?string $traveller): void {
		if (!$draft->legsReadable || $incoming === []) {
			return;
		}
		$pairing = new LegPairing(
			array_map(static fn (array $slot): ?array => is_array($slot['leg']) ? $slot['leg'] : null, $draft->legs),
			$incoming,
			array_map(static fn (array $slot): bool => $slot['from'] !== null, $draft->legs),
		);
		$draft->legsNotPlaced = $draft->legsNotPlaced || $pairing->leftOver !== [];

		foreach ($pairing->pairs as $c => $i) {
			$draft->setLeg($c, $this->planLeg($draft, $draft->legs[$c], $incoming[$i], $traveller));
		}
		$isNew = fn (array $leg): array => $this->newLeg($draft, $leg, $traveller);

		$blocks = $pairing->blocks;
		// From the end, so that the positions of the ones before stay right.
		usort($blocks, static fn (array $a, array $b): int => $b['first'] <=> $a['first']);
		foreach ($blocks as $block) {
			$out = array_slice($draft->legs, $block['first'], $block['last'] - $block['first'] + 1);
			$in = array_map($isNew, array_slice($incoming, $block['from'], $block['to'] - $block['from'] + 1));
			$positions = array_column($out, 'from');
			$first = $positions[0] ?? null;
			// A run is of neighbours, so its positions are consecutive.
			$last = end($positions);
			if (!is_int($first) || !is_int($last)) {
				continue;
			}
			$age = null;
			for ($i = $first; $i <= $last; $i++) {
				$age = max($age, $draft->ages->ofLeg($i));
			}
			if (!$draft->allows(
				UpdateChange::REPLACE_LEGS,
				'segments.' . (string)$first . '-' . (string)$last,
				array_column($out, 'leg'),
				$in,
				$age,
			)) {
				continue;
			}
			$number = count($draft->blocks);
			$draft->blocks[] = ['first' => $first, 'last' => $last];
			array_splice(
				$draft->legs,
				$block['first'],
				count($out),
				array_map(static fn (array $leg): array => ['leg' => $leg, 'from' => null, 'block' => $number], $in),
			);
		}

		$count = count(self::records($draft->before->details['segments'] ?? null, true));
		foreach ($pairing->added as $i) {
			$leg = $isNew($incoming[$i]);
			$added = count(array_filter($draft->legs, static fn (array $slot): bool => $slot['from'] === null && $slot['block'] === null));
			if ($draft->allows(UpdateChange::ADD_LEG, 'segments.' . (string)($count + $added), null, $leg, $draft->ages->ofLegSet())) {
				$draft->legs[] = ['leg' => $leg, 'from' => null, 'block' => null];
			}
		}
	}

	/**
	 * @param array{leg: mixed, from: ?int, block: ?int} $slot
	 * @param array<array-key, mixed> $said
	 */
	private function planLeg(UpdateDraft $draft, array $slot, array $said, ?string $traveller): mixed {
		$leg = $slot['leg'];
		if (!is_array($leg)) {
			return $leg;
		}
		// A leg this same email brought in has no age to compare with.
		$path = $slot['from'] === null ? null : 'segments.' . (string)$slot['from'] . '.';

		if (($said['cancelled'] ?? null) === true) {
			if (($leg['cancelled'] ?? null) !== true && $draft->status !== 'cancelled'
				&& ($path === null || $draft->allows(UpdateChange::CANCEL_LEG, $path . 'cancelled', null, true, $draft->ages->ofLeg((int)$slot['from'])))) {
				$leg['cancelled'] = true;
			}
			return $leg;
		}

		foreach (['departure', 'arrival'] as $end) {
			$leg = $this->compareTime($draft, $leg, $said, $end . 'Local', $end . 'Timezone', $path);
		}
		$fields = [$draft->before->type === 'flight' ? 'flightNumber' : 'serviceNumber' => self::SERVICE] + self::LEG_FIELDS;
		foreach ($fields as $key => $how) {
			$leg = $this->compare($draft, $leg, $said, $key, $how, $path);
		}
		return $this->planSeats($draft, $leg, $said, $traveller, $path);
	}

	/**
	 * A leg as it goes on the booking, with the seat under the traveller whose it is.
	 *
	 * @param array<array-key, mixed> $leg
	 * @return array<array-key, mixed>
	 */
	private function newLeg(UpdateDraft $draft, array $leg, ?string $traveller): array {
		unset($leg['cancelled']);
		$bare = $leg;
		unset($bare['seat'], $bare['seats'], $bare['coach']);
		return $this->hasOthers($draft, $traveller) ? $this->planSeats($draft, $bare, $leg, $traveller, null) : $leg;
	}

	/** Whether the booking has travellers besides this one. */
	private function hasOthers(UpdateDraft $draft, ?string $traveller): bool {
		if ($traveller === null) {
			return false;
		}
		foreach (self::records($draft->details['passengers'] ?? null) as $person) {
			$name = UpdateDraft::text($person['name'] ?? null);
			if ($name !== null && !UpdateComparison::sameName($name, $traveller)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Seats, which belong to a traveller and a leg.
	 *
	 * A leg has either one `seat` or a list of them by traveller. An email that
	 * names one traveller of several gives that traveller's seat, not the leg's.
	 *
	 * @param array<array-key, mixed> $leg
	 * @param array<array-key, mixed> $said
	 * @return array<array-key, mixed>
	 */
	private function planSeats(UpdateDraft $draft, array $leg, array $said, ?string $traveller, ?string $path): array {
		$seats = $leg['seats'] ?? [];
		if (!is_array($seats) || !array_is_list($seats)) {
			return $leg;
		}
		$incoming = [];
		$list = self::records($said['seats'] ?? null);
		foreach ($list as $seat) {
			$incoming[] = [
				// Of several seats, one without a name is anybody's.
				'passenger' => $this->knownAs($draft, UpdateDraft::text($seat['passenger'] ?? null)) ?? (count($list) === 1 ? $traveller : null),
				'coach' => UpdateDraft::text($seat['coach'] ?? null),
				'seat' => UpdateDraft::text($seat['seat'] ?? null),
			];
		}
		$one = ['passenger' => $traveller, 'coach' => UpdateDraft::text($said['coach'] ?? null), 'seat' => UpdateDraft::text($said['seat'] ?? null)];
		if ($incoming === []) {
			$incoming = [$one];
		}
		$incoming = array_values(array_filter($incoming, static fn (array $seat): bool => $seat['seat'] !== null || $seat['coach'] !== null));
		if ($incoming === []) {
			return $leg;
		}

		$ownSeat = UpdateDraft::text($leg['seat'] ?? null);
		$ownCoach = UpdateDraft::text($leg['coach'] ?? null);
		$hasOwn = $ownSeat !== null || $ownCoach !== null;
		$travellers = self::records($draft->details['passengers'] ?? null);
		if ($seats === [] && count($incoming) === 1 && !$this->hasOthers($draft, $incoming[0]['passenger'])
			&& ($hasOwn ? count($travellers) < 2 || $incoming[0]['passenger'] === null : $draft->before->type === 'flight')) {
			foreach (['coach', 'seat'] as $key) {
				$leg = $this->compare($draft, $leg, $incoming[0], $key, self::CODE, $path);
			}
			return $leg;
		}

		// By traveller. The leg's own seat goes on the list as well, or it would no
		// longer be seen; but only once there is something new to put beside it.
		$moved = $seats === [] && $hasOwn;
		if ($moved) {
			$before = self::records($draft->before->details['passengers'] ?? null);
			$own = ['passenger' => count($before) === 1 ? UpdateDraft::text($before[0]['name'] ?? null) : null];
			foreach (['coach' => $ownCoach, 'seat' => $ownSeat] as $key => $value) {
				if ($value !== null) {
					$own[$key] = $value;
				}
			}
			$seats = [$own];
		}
		$stored = $seats;
		$knownPath = $path;
		// The named ones first, and each finds its own: a seat without a name is
		// not a new one for a traveller this email just gave another.
		usort($incoming, static fn (array $a, array $b): int => ($a['passenger'] === null) <=> ($b['passenger'] === null));
		$taken = [];
		foreach ($incoming as $seat) {
			$at = $this->findSeat(array_diff_key($seats, $taken), $seat, count($travellers) < 2 && count($seats) === 1);
			$taken[$at ?? count($seats)] = true;
			if ($at === null) {
				$record = array_filter($seat, static fn (?string $value): bool => $value !== null);
				if ($path === null || $draft->allows(UpdateChange::FIELD, $path . 'seats.' . (string)count($seats), null, $record, null)) {
					$seats[] = $record;
				}
				continue;
			}
			$now = $seats[$at];
			if (!is_array($now)) {
				continue;
			}
			$seatPath = match (true) {
				$knownPath === null || $at >= count($stored) => null,
				$moved => $knownPath,
				default => $knownPath . 'seats.' . (string)$at . '.',
			};
			foreach (['coach', 'seat'] as $key) {
				$now = $this->compare($draft, $now, $seat, $key, self::CODE, $seatPath);
			}
			// Whose seat it is, once it is known to be this very seat: without the
			// name, the traveller's next seat would be put beside it.
			if (self::isSeat($now, $seat)) {
				$now = $this->compare($draft, $now, $seat, 'passenger', self::FILL, $seatPath === null ? null : (string)$path . 'seats.' . (string)$at . '.');
			}
			$seats[$at] = $now;
		}
		if (LegLayout::same($seats, $stored)) {
			return $leg;
		}
		if ($moved) {
			foreach (['coach', 'seat'] as $key) {
				if (array_key_exists($key, $leg)) {
					$leg[$key] = null;
				}
			}
		}
		$leg['seats'] = $seats;
		return $leg;
	}

	/** The booking's name for somebody the email names. */
	private function knownAs(UpdateDraft $draft, ?string $name): ?string {
		foreach ($draft->names as ['said' => $said, 'known' => $known]) {
			if ($name !== null && UpdateComparison::sameName($said, $name)) {
				return $known;
			}
		}
		return $name;
	}

	/** A corrected name is corrected on the seats too, or they are nobody's. */
	private function renameSeats(UpdateDraft $draft, string $old, string $new): void {
		foreach ($draft->legs as $i => $slot) {
			$leg = $slot['leg'];
			if (!is_array($leg) || !isset($leg['seats']) || !is_array($leg['seats'])) {
				continue;
			}
			$seats = $leg['seats'];
			foreach ($seats as $s => $seat) {
				$name = is_array($seat) ? UpdateDraft::text($seat['passenger'] ?? null) : null;
				if (is_array($seat) && $name !== null && UpdateComparison::sameName($name, $old)) {
					$seat['passenger'] = $new;
					$seats[$s] = $seat;
				}
			}
			$leg['seats'] = $seats;
			$draft->setLeg($i, $leg);
		}
	}

	/**
	 * @param array<int, mixed> $seats
	 * @param bool $isOnlySeat whether it can only be the one traveller's
	 * @param array{passenger: ?string, coach: ?string, seat: ?string} $wanted
	 */
	private function findSeat(array $seats, array $wanted, bool $isOnlySeat): ?int {
		$fits = [];
		foreach ($seats as $i => $seat) {
			if (!is_array($seat)) {
				continue;
			}
			$name = UpdateDraft::text($seat['passenger'] ?? null);
			if ($name === null && $wanted['passenger'] === null) {
				return $i;
			}
			if ($name !== null && $wanted['passenger'] !== null) {
				if (UpdateComparison::sameName($name, $wanted['passenger'])) {
					return $i;
				}
				if (UpdateComparison::nameContains($name, $wanted['passenger'])) {
					$fits[] = $i;
				}
				continue;
			}
			// One side has no name: the only traveller's, or the very same seat.
			if ($isOnlySeat || self::isSeat($seat, $wanted)) {
				$fits[] = $i;
			}
		}
		return count($fits) === 1 ? $fits[0] : null;
	}

	/**
	 * Whether a seat on the list is the one an email gives. A coach the email leaves
	 * out is not known, so it does not count against it.
	 *
	 * @param array<array-key, mixed> $seat
	 * @param array{passenger: ?string, coach: ?string, seat: ?string} $wanted
	 */
	private static function isSeat(array $seat, array $wanted): bool {
		return $wanted['seat'] !== null
			&& UpdateComparison::sameCode(UpdateDraft::text($seat['seat'] ?? null), $wanted['seat'], 'seat')
			&& ($wanted['coach'] === null || UpdateComparison::sameCode(UpdateDraft::text($seat['coach'] ?? null), $wanted['coach'], 'coach'));
	}

	/* ------------------------------------------------------------------ values */

	/**
	 * One field, by the rule for its kind.
	 *
	 * @param array<array-key, mixed> $now
	 * @param array<array-key, mixed> $said
	 * @param self::FILL|self::TEXT|self::PLACE|self::NAME|self::SERVICE|self::CODE $how
	 * @param string|null $path what comes before the key in the booking; null for
	 *                          something this same email brought in
	 * @return array<array-key, mixed> $now, with the new value where there is one
	 */
	private function compare(UpdateDraft $draft, array $now, array $said, string $key, string $how, ?string $path): array {
		$new = UpdateDraft::text($said[$key] ?? null);
		$raw = $now[$key] ?? null;
		if ($new === null || is_array($raw)) {
			return $now;
		}
		$current = UpdateDraft::text($raw);
		$same = $current !== null && match ($how) {
			self::FILL => true,
			self::TEXT => UpdateComparison::saysNoMore($new, $current),
			self::PLACE => UpdateComparison::samePlace($new, $current) !== false,
			self::NAME => UpdateComparison::sameName($new, $current) || UpdateComparison::nameContains($new, $current),
			self::SERVICE => UpdateComparison::sameService($new, $current),
			self::CODE => $key === 'ticketNumber'
				? UpdateComparison::ticket($new) === UpdateComparison::ticket($current)
				: UpdateComparison::sameCode($new, $current, $key),
		};
		if (!$same && ($path === null
			|| $draft->allows(UpdateChange::FIELD, $path . $key, $raw, $new, $current === null ? null : $draft->ages->of($path . $key)))) {
			$now[$key] = $new;
		}
		return $now;
	}

	/**
	 * A time, and the timezone it is in, which goes where its time goes.
	 *
	 * @param array<array-key, mixed> $now
	 * @param array<array-key, mixed> $said
	 * @return array<array-key, mixed>
	 */
	private function compareTime(UpdateDraft $draft, array $now, array $said, string $key, string $zoneKey, ?string $path): array {
		$raw = $now[$key] ?? null;
		$text = UpdateDraft::text($said[$key] ?? null);
		if (is_array($raw)) {
			return $now;
		}
		$new = $text === null ? null : UpdateComparison::newTime(UpdateDraft::text($raw), $text);
		$changed = false;
		if ($new !== null) {
			[$time, $fills] = $new;
			$changed = $path === null
				|| $draft->allows(UpdateChange::FIELD, $path . $key, $raw, $time, $fills ? null : $draft->ages->of($path . $key));
			if (!$changed) {
				return $now;
			}
			$now[$key] = $time;
		}
		$zone = UpdateDraft::text($said[$zoneKey] ?? null);
		$currentZone = UpdateDraft::text($now[$zoneKey] ?? null);
		if ($zone !== null && ($currentZone === null || ($changed && $currentZone !== $zone))) {
			$now[$zoneKey] = $zone;
		}
		return $now;
	}

	/**
	 * The entries that can be read.
	 *
	 * @param bool $all with an empty one in place of each that cannot, to keep positions
	 * @return list<array<array-key, mixed>>
	 */
	private static function records(mixed $list, bool $all = false): array {
		$records = [];
		foreach (is_array($list) && array_is_list($list) ? $list : [] as $entry) {
			if (is_array($entry)) {
				$records[] = $entry;
			} elseif ($all) {
				$records[] = [];
			}
		}
		return $records;
	}

	/* ---------------------------------------------------------- apply and undo */

	private static function isLegMove(UpdateChange $change): bool {
		return in_array($change->kind, [UpdateChange::REPLACE_LEGS, UpdateChange::ADD_LEG, UpdateChange::ORDER_LEGS], true);
	}

	/**
	 * @param list<UpdateChange> $changes
	 */
	private static function movesLegs(array $changes): bool {
		return array_filter($changes, self::isLegMove(...)) !== [];
	}

	/**
	 * @return array{status: ?string, provider: ?string, bookingReference: ?string, confirmationNumber: ?string}
	 */
	private static function header(BookingState $state): array {
		return [
			'status' => $state->status,
			'provider' => $state->provider,
			'bookingReference' => $state->bookingReference,
			'confirmationNumber' => $state->confirmationNumber,
		];
	}

	/**
	 * @param array{status: ?string, provider: ?string, bookingReference: ?string, confirmationNumber: ?string, ...} $header
	 * @param array<array-key, mixed> $details
	 */
	private static function state(string $type, array $header, array $details): BookingState {
		return new BookingState($type, $header['status'] ?? 'active', $header['provider'], $header['bookingReference'], $header['confirmationNumber'], $details);
	}

	/**
	 * @param list<string> $path
	 */
	private static function read(mixed $from, array $path): mixed {
		foreach ($path as $key) {
			if (!is_array($from)) {
				return null;
			}
			$from = $from[$key] ?? null;
		}
		return $from;
	}

	/**
	 * @param array<array-key, mixed> $into
	 * @param non-empty-list<string> $path
	 * @return array<array-key, mixed>
	 */
	private static function write(array $into, array $path, mixed $value): array {
		$key = array_shift($path);
		if ($path !== []) {
			$part = $into[$key] ?? [];
			$into[$key] = self::write(is_array($part) ? $part : [], $path, $value);
		} elseif ($value === null) {
			unset($into[$key]);
		} else {
			$into[$key] = $value;
		}
		return $into;
	}
}
