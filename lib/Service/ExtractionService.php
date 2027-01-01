<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Exception\ExtractionException;
use OCA\TravelManager\Service\Dto\ExtractedBooking;
use OCA\TravelManager\Service\Dto\ExtractionIssue;
use OCA\TravelManager\Service\Dto\ExtractionResult;
use OCA\TravelManager\Service\Dto\UndatedBooking;

/**
 * Pure, dependency-free extraction core: builds the LLM prompt and parses /
 * repairs / validates the raw text response into typed bookings.
 *
 * The model classifies each booking and emits a per-type `details` object; this
 * class validates the header, normalises the dates that anchor each type and
 * otherwise passes the details through verbatim, so the JSON shape can be tuned
 * from the prompt without code or schema changes.
 *
 * Kept free of Nextcloud services so it can be unit-tested directly (the LLM and
 * IMAP boundaries are mocked elsewhere). See V7.
 */
class ExtractionService {
	// Canonical booking type strings; mirrored by Booking::TYPE_* constants.
	public const ALLOWED_TYPES = [
		'flight',
		'accommodation',
		'car_rental',
		'train',
		'bus',
	];

	/**
	 * Types whose `details` is a list of legs anchored on `departureLocal`.
	 * Train and bus share the flight shape because the fact is the same one — a
	 * sequence of timed hops between places — and one validator covering all
	 * three is one place for the anti-hallucination rule to live.
	 */
	private const SEGMENTED_TYPES = ['flight', 'train', 'bus'];

	public const ALLOWED_STATUSES = ['confirmed', 'cancelled', 'changed'];

	private const ACCEPTED_DATE_FORMATS = [
		'Y-m-d\TH:i:s',
		'Y-m-d\TH:i',
		'Y-m-d H:i:s',
		'Y-m-d H:i',
		'Y-m-d',
	];

	/** What stands where a name should, compared as a whole: nobody is called just this. */
	private const PLACEHOLDER_NAMES = [
		'your name', 'name', 'full name', 'string', 'null', 'unknown', 'n a',
		'traveler', 'traveller', 'passenger', 'guest', 'customer',
		'dear traveler', 'dear traveller', 'dear passenger', 'dear guest', 'dear customer',
	];

	public function __construct(
		private BookingMatcher $matcher = new BookingMatcher(),
	) {
	}

	/**
	 * Build the instruction prompt for core:text2text. The model must return
	 * ONLY the JSON object described by the schema.
	 *
	 * @param string|null $receivedOn `Y-m-d`, what a date without a year is read by
	 */
	public function buildPrompt(string $emailText, ?string $subject = null, ?string $receivedOn = null): string {
		$subjectLine = $subject !== null && $subject !== '' ? "SUBJECT: {$subject}\n\n" : '';

		$receivedLine = $receivedOn !== null ? "RECEIVED: {$receivedOn}\n" : '';

		return $this->promptTemplate() . "\n\nEMAIL:\n" . $receivedLine . $subjectLine . $emailText;
	}

	/**
	 * Everything sent to the model ahead of the email itself: the rules and the
	 * schema.
	 *
	 * Split out of buildPrompt so the settings screens can show exactly what the
	 * app asks for without an email wrapped around it — the alternative was
	 * rendering the template against a made-up email, which puts words on a
	 * debugging screen that were never sent.
	 */
	public function promptTemplate(): string {
		$schema = <<<'JSON'
{
  "bookings": [
    {
      "type": "flight | accommodation | car_rental | train | bus",
      "provider": "the company that DELIVERS the service (airline / hotel / rental desk), not the agency or website booked through | null",
      "booking_reference": "string | null",
      "confirmation_number": "string | null",
      "status": "confirmed | cancelled | changed",
      "title": "short human-readable title | null",
      "confidence": 0.0,
      "details": { "... type-specific, see below ..." }
    }
  ]
}

DETAILS when type = "flight":
{
  "passengers": [ { "name": "string", "frequentFlyer": "string | null", "ticketNumber": "e-ticket number for this passenger | null", "baggage": "string | null" } ],
  "segments": [ {
    "carrier": "marketing airline | null",
    "operatingCarrier": "operating airline | null",
    "flightNumber": "string | null",
    "origin": "airport/city | null",
    "destination": "airport/city | null",
    "departureLocal": "YYYY-MM-DDTHH:MM:SS | null",
    "departureTimezone": "IANA name | null",
    "arrivalLocal": "YYYY-MM-DDTHH:MM:SS | null",
    "arrivalTimezone": "IANA name | null",
    "cabinClass": "string | null",
    "seat": "string | null",
    "terminal": "string | null",
    "gate": "string | null",
    "cancelled": "true only when the email says THIS leg is cancelled | null"
  } ]
}

DETAILS when type = "train" or type = "bus":
{
  "retailer": "the agency, website or ticket seller the journey was bought through, e.g. Easybook or SNCB International | null",
  "passengers": [ { "name": "string", "ticketNumber": "string | null", "baggage": "string | null" } ],
  "segments": [ {
    "carrier": "the company operating this leg, e.g. Perdana Express or InterCity | null",
    "serviceNumber": "the train or coach service number, e.g. 9567 or KD-74 | null",
    "origin": "station or terminal | null",
    "destination": "station or terminal | null",
    "departureLocal": "YYYY-MM-DDTHH:MM:SS | null",
    "departureTimezone": "IANA name | null",
    "arrivalLocal": "YYYY-MM-DDTHH:MM:SS | null",
    "arrivalTimezone": "IANA name | null",
    "fareClass": "e.g. 2nd Class / Standard / Economy | null",
    "seats": [ { "passenger": "name | null", "coach": "coach or carriage | null", "seat": "string | null" } ],
    "platform": "string | null",
    "cancelled": "true only when the email says THIS leg is cancelled | null"
  } ]
}

DETAILS when type = "car_rental":
{
  "supplier": "broker/booking site the hire was arranged through, e.g. Holiday Autos | null",
  "rentalCompany": "company you collect the car from, e.g. Europcar — this is also the provider | null",
  "carType": "e.g. Compact - VW Golf or similar | null",
  "carFeatures": [ "automatic", "air conditioning", "unlimited mileage" ],
  "driver": { "name": "string | null" },
  "pickup":  { "location": "string | null", "local": "YYYY-MM-DDTHH:MM:SS | null", "timezone": "IANA name | null" },
  "dropoff": { "location": "string | null", "local": "YYYY-MM-DDTHH:MM:SS | null", "timezone": "IANA name | null" }
}

DETAILS when type = "accommodation":
{
  "propertyName": "string | null",
  "address": "string | null",
  "checkIn":  { "local": "YYYY-MM-DDTHH:MM:SS | null", "timezone": "IANA name | null" },
  "checkOut": { "local": "YYYY-MM-DDTHH:MM:SS | null", "timezone": "IANA name | null" },
  "roomType": "string | null",
  "board": "e.g. room only / breakfast / half board | null",
  "numberOfRooms": 1,
  "guests": [ { "name": "string" } ]
}
JSON;

		$rules = implode("\n", [
			'You extract travel bookings from a single email.',
			// Some booking emails say only "your ticket is attached". The PDF's text
			// rides along under a heading per file (MessageText::section); tabs are
			// column breaks, which is what keeps a ticket's table rows apart.
			'The email may be followed by text taken from its PDF attachments, each starting with a line '
				. '"--- ATTACHMENT: <name> ---". Treat that text as part of the email. A tab in it separates '
				. 'columns of a table. When the email body and an attachment describe the same booking, return it once.',
			'First classify each booking as flight, accommodation, car_rental, train or bus, then output ONLY that type\'s details object.',
			'Return ONLY a JSON object matching the schema below. No prose, no markdown fences.',
			'Only include bookings of type flight, accommodation, car_rental, train or bus.',
			'booking_reference and confirmation_number are different identifiers. Include both when the email shows both, '
				. 'and put a lone identifier in booking_reference with confirmation_number null — never the other way round.',
			// An aggregator email can carry nine identifier-shaped values, and the
			// two columns were being filled by whichever came first rather than by
			// which ones the traveller needs. Role, not order.
			'When the email shows several booking identifiers, booking_reference is the one the traveller presents in order '
				. 'to travel — the boarding code, the PNR, the code tickets are collected or checked in with — and '
				. 'confirmation_number is the one identifying the order or transaction with the seller (order code, order '
				. 'number, reference number). Prefer those two roles over any other identifier in the email.',
			// Both observed rail/coach emails carry an identifier that looks like a
			// reference and belongs to something other than this booking: a customer
			// number that is the same in every email the sender ever writes, and a
			// service number shared by everyone travelling that route. Either one
			// landing in an identifier field makes two unrelated bookings look like
			// one, which is the single irreversible mistake duplicate detection can
			// make — so the rule is stated by class rather than by example.
			'An identifier must name THIS booking. A customer or account number, a loyalty or frequent-flyer number, '
				. 'a VAT number, an invoice or transaction line id, and a route, trip or service number are NOT booking '
				. 'identifiers: never put them in booking_reference or confirmation_number.',
			// Observed on an Amadeus e-ticket: the e-ticket number went into
			// confirmation_number beside the PNR, which makes a per-passenger
			// number a key that duplicate detection matches bookings on. But a
			// Flibco shuttle ticket has no other reference — its ticket number is
			// what you manage the booking with — and without it the outward and
			// return were left with only their shared order number.
			'A ticket or e-ticket number always goes in that passenger\'s ticketNumber. When the document also gives a '
				. 'booking reference or PNR, the ticket number is NOT an identifier: never put it in booking_reference or '
				. 'confirmation_number. When the ticket number is the only reference the booking itself has (as on many '
				. 'coach and shuttle tickets), it is the booking_reference as well.',
			'provider is the operator that delivers the service: the airline, the hotel, the rental desk you collect the car from, '
				. 'the train or coach company that runs the service. '
				. 'When the email comes from an agency, broker or booking site, that name belongs in the type-specific details field '
				. 'for it (car_rental.supplier, train.retailer, bus.retailer) and NOT in provider. '
				. 'Only when the email never names the operating company may the seller stand in provider as well.',
			'A round-trip flight has two segments; multi-leg flights have one segment per leg. Train and bus journeys work the same way: '
				. 'one segment per leg, and a connection is a new leg.',
			'Put a train or coach service number in segments[].serviceNumber, never in booking_reference. Some emails print it after '
				. 'the leg it belongs to rather than before it — attach it to that leg.',
			// A rail booking states seats per passenger per leg: two travellers over
			// an outbound and a return is four different seats, and a single field
			// per leg can only keep one of them.
			'Seats are per passenger AND per leg. Put one entry in that leg\'s seats array for each passenger travelling on it, '
				. 'with the coach or carriage on the same entry. When the email gives a seat but does not say whose it is, '
				. 'use one entry with passenger null.',
			// Observed: a coach email prints each seat inside the passenger's own
			// block, the passenger object has no seat field, and the seats were
			// dropped entirely rather than moved to the leg.
			'A seat printed inside a passenger\'s own block still belongs to the leg that passenger is travelling on: put it '
				. 'in that segment\'s seats array together with the passenger\'s name. There is no seat field on a passenger. '
				. 'Never leave a seat out because of where in the email it was printed.',
			'When a summary line lists seats or tickets together and a per-passenger block also gives them one by one, the '
				. 'per-passenger block is authoritative — the summary may pair them in a different order.',
			// Observed: "Class: Q" became cabinClass "Economy", and in other runs "Q".
			'Give cabinClass only when the document names the cabin (Economy, Premium Economy, Business, First). A fare or '
				. 'booking class letter such as "Class: Q" is not a cabin: leave cabinClass null.',
			'status describes the booking as a whole. Use "cancelled" only when ALL of it is cancelled. When only some legs are '
				. 'cancelled, use "changed" and set "cancelled": true on each of those legs. Use "changed" as well when the email '
				. 'changes or adds to a booking made earlier. Otherwise use "confirmed".',
			// A follow-up is matched to the booking by its reference and then read as
			// "what is new", so a gap is harmless and a guess to fill it is not.
			'An email that cancels, changes or adds to a booking made earlier often leaves things out. Still return that booking, '
				. 'with its identifiers and only what the email says. A date the email does not give is null: never guess it.',
			'When the email gives both an old and a new value, as in "moved from 10:05 to 11:40", return only the new one.',
			'An offer to buy something, such as a seat, a bag, an upgrade, a hotel or a car, is not part of the booking: leave it out.',
			'Give every segment a full date AND time whenever the email states them. When the email states the journey date once and later legs show only a time, '
				. 'use that date, rolling to the next day when a time is earlier than the leg before it.',
			// Observed: "25 May" in an email sent in May 2026 came back as 2023.
			'When a date has no year, work it out from the day the email was sent: use the first such date on or after that day, '
				. 'unless the email is about something already past. For a forwarded email that is the "Sent" or "Date" line of the '
				. 'original message, otherwise the RECEIVED line above the email. Never use a year from anywhere else.',
			'An outbound and a return with separate booking references or tickets are two bookings; when one reference covers both, '
				. 'they are one booking with a segment for each.',
			'Extract traveller names only. Never extract nationality, gender, date of birth, phone number, email or postal address '
				. 'for a traveller, even when the email states them.',
			// Observed: "Dear Traveler" came back as a passenger called "your name".
			'When the email names no traveller, leave the list of passengers or guests empty. A form of address such as '
				. '"Dear Traveler" is not a name.',
			'Times are LOCAL wall-clock at the relevant place. Do NOT convert timezones.',
			'Use null (or omit) for anything not present in the email. Never invent dates, references or names.',
			'If the email contains no such booking, return {"bookings": []}.',
			// Last, for recency: observed failure mode is a response that is one
			// closing brace short, which is unparseable however good the content is.
			'The response MUST be syntactically valid JSON that parses on the first attempt.',
			'Close every brace and bracket you open. Count them before answering: the '
				. 'response ends with the closing brace of the root object, after the closing '
				. 'brace of each booking and the closing bracket of the "bookings" array.',
			'Never truncate the response or stop mid-object.',
		]);

		return $rules . "\n\nSCHEMA:\n" . $schema;
	}

	/**
	 * Parse and validate a raw LLM response into bookings.
	 *
	 * Rejections are reported alongside the survivors rather than swallowed, so
	 * "this email held no booking" stays distinguishable from "it held one we
	 * refused" — see ExtractionResult. One refused only for its dates that has a
	 * reference is neither yet: it may be a follow-up, see UndatedBooking.
	 *
	 * @param string|null $emailText what the model was given, to tell a year it read from one it made up
	 * @param string|null $sentOn when the email was written, `Y-m-d`
	 * @throws ExtractionException when the response is not recoverable JSON
	 */
	public function parseAndValidate(string $rawOutput, ?string $emailText = null, ?string $sentOn = null): ExtractionResult {
		$repair = $this->repairJson($rawOutput);
		if ($repair['refusal'] !== null) {
			throw new ExtractionException($repair['refusal']);
		}
		$json = $repair['json'];
		if ($json === null) {
			throw new ExtractionException('No JSON object found in LLM response');
		}

		/** @var ExtractionIssue[] $issues */
		$issues = [];
		if ($repair['note'] !== null) {
			$issues[] = new ExtractionIssue(
				ExtractionIssue::REASON_REPAIRED_JSON,
				'The model returned malformed JSON, repaired before parsing: ' . $repair['note'],
				false,
			);
		}

		// Big integers as strings: an unquoted 16-digit ticket number overflows
		// PHP's int, and as a float it would come back rounded — a different
		// number that still looks like a plausible identifier.
		$decoded = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
		if (!is_array($decoded)) {
			throw new ExtractionException('LLM response is not valid JSON');
		}

		$rawBookings = $decoded['bookings'] ?? null;
		if (!is_array($rawBookings)) {
			throw new ExtractionException('LLM response is missing a "bookings" array');
		}
		if ($repair['lost'] !== null) {
			// Nothing read and something missing is not "no booking": closing
			// `{"bookings": [` gives an empty list that would read as exactly that.
			if ($rawBookings === []) {
				throw new ExtractionException('LLM response is incomplete and no booking could be read from it');
			}
			$issues[] = new ExtractionIssue(
				ExtractionIssue::REASON_INCOMPLETE_JSON,
				'The model returned incomplete JSON: ' . $repair['lost'],
				true,
			);
		}

		$years = $emailText === null ? null : new YearGuard($emailText, $sentOn);
		$bookings = [];
		/** @var list<UndatedBooking> $undated */
		$undated = [];
		foreach ($rawBookings as $rawBooking) {
			if (!is_array($rawBooking)) {
				$issues[] = new ExtractionIssue(
					ExtractionIssue::REASON_MALFORMED,
					'Dropped a "bookings" entry that was not an object',
					true,
				);
				continue;
			}
			$booking = $this->validateBooking($rawBooking, $issues, $undated, $years);
			if ($booking !== null) {
				$bookings[] = $booking;
			}
		}
		return new ExtractionResult($bookings, $issues, $undated);
	}

	/**
	 * @param ExtractionIssue[] $issues collector for anything rejected or trimmed
	 * @param list<UndatedBooking> $undated collector for what only lacks its dates
	 */
	private function validateBooking(array $raw, array &$issues, array &$undated, ?YearGuard $years): ?ExtractedBooking {
		// Classify: an unrecognised type falls through the match default to null.
		$type = strtolower($this->nullableString($raw['type'] ?? null) ?? '');
		$rawDetails = $this->asArray($raw['details'] ?? null);
		$label = $this->label($raw);

		if (!in_array($type, self::ALLOWED_TYPES, true)) {
			$issues[] = new ExtractionIssue(
				ExtractionIssue::REASON_UNKNOWN_TYPE,
				$label . ': type "' . ($type === '' ? '(missing)' : $type) . '" is not one of '
					. implode(', ', self::ALLOWED_TYPES),
				true,
			);
			return null;
		}

		$rawDetails = $this->withoutPlaceholderNames($rawDetails, $type);
		if ($years !== null) {
			[$rawDetails, $corrected] = $years->correct($rawDetails, $this->normalizeDate(...));
			if ($corrected !== null) {
				$issues[] = new ExtractionIssue(ExtractionIssue::REASON_CORRECTED_YEAR, $label . ': ' . $corrected, false);
			}
		}

		$validated = match (true) {
			in_array($type, self::SEGMENTED_TYPES, true) => $this->validateSegmentedDetails($rawDetails, $type, $label, $issues),
			$type === 'car_rental' => $this->validateCarRentalDetails($rawDetails, $label),
			default => $this->validateAccommodationDetails($rawDetails, $label),
		};
		[$details, $followUpDetails, $refusal] = $validated;
		[$startDate, $endDate] = $this->span($type, $details);

		$status = strtolower($this->nullableString($raw['status'] ?? null) ?? 'confirmed');
		if (!in_array($status, self::ALLOWED_STATUSES, true)) {
			$status = 'confirmed';
		}

		$booking = new ExtractedBooking(
			$type,
			$this->nullableString($raw['provider'] ?? null),
			$this->identifier($raw['booking_reference'] ?? null),
			$this->identifier($raw['confirmation_number'] ?? null),
			$status,
			$this->nullableString($raw['title'] ?? null),
			$details,
			$startDate,
			$endDate,
			$this->nullableFloat($raw['confidence'] ?? null),
			$followUpDetails,
		);
		if ($refusal === null) {
			return $booking;
		}

		// Anti-hallucination: a booking without its anchoring date(s) is dropped,
		// unless its reference may still lead to one the user has.
		if ($this->matcher->identifierSet($booking->bookingReference, $booking->confirmationNumber) === []) {
			$issues[] = $refusal;
		} else {
			$undated[] = new UndatedBooking($booking, $refusal);
		}
		return null;
	}

	/**
	 * Validate the legs of a flight, train or bus journey.
	 *
	 * One validator for all three because the fact is the same: a sequence of
	 * timed hops, each anchored on `departureLocal`, which is the field the
	 * anti-hallucination rule turns on. Only the wording differs, so `$noun`
	 * carries the booking type into the issue messages and nothing else does.
	 *
	 * @param array<array-key, mixed> $details
	 * @param string $noun the booking type, used to word any issue raised
	 * @param ExtractionIssue[] $issues collector for lost legs
	 * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>, 2: ?ExtractionIssue} details, what a follow-up said, and why it cannot be stored
	 */
	private function validateSegmentedDetails(array $details, string $noun, string $label, array &$issues): array {
		$segments = [];
		$followUp = [];
		/** @var list<string> $unusable what each rejected segment offered, for the issue text */
		$unusable = [];
		$seen = 0;
		foreach ($this->segmentList($details['segments'] ?? null) as $rawSegment) {
			// Counted whatever it is: an entry that is not an object is still a
			// leg the model meant, and "no segments" would misdescribe it.
			$seen++;
			if (!is_array($rawSegment)) {
				$unusable[] = 'an entry that was not an object';
				continue;
			}
			$offered = $this->rawValue($rawSegment['departureLocal'] ?? null);
			$departure = $this->normalizeDate($rawSegment['departureLocal'] ?? null);
			$rawSegment['departureLocal'] = $departure;
			$rawSegment['arrivalLocal'] = $this->normalizeDate($rawSegment['arrivalLocal'] ?? null);
			$rawSegment = $this->numbersAsStrings($rawSegment, ['flightNumber', 'serviceNumber']);
			$rawSegment = $this->cancelledFlag($rawSegment);
			if ($departure === null) {
				// Not a leg to store, but a follow-up may well name one by its
				// number alone: "seat 14C on SK123".
				$unusable[] = $offered;
				if ($this->isRecognisable($rawSegment)) {
					$followUp[] = $rawSegment;
				}
				continue;
			}
			$segments[] = $rawSegment;
			$followUp[] = $rawSegment;
		}

		// What the rejected legs carried is what the prompt gets tuned against,
		// as the car and hotel issues already quote theirs.
		$got = $unusable === [] ? '' : ' (got ' . implode(', ', $unusable) . ')';
		$refusal = null;
		if ($segments === []) {
			$refusal = new ExtractionIssue(
				ExtractionIssue::REASON_MISSING_DEPARTURE,
				$label . ': ' . $noun . ' dropped — ' . ($seen === 0
					? 'details contained no segments'
					: 'none of its ' . $seen . ' segment(s) had a parseable departureLocal' . $got),
				true,
			);
		}

		// The booking survives, but silently losing a leg would misreport the trip.
		$lost = $seen - count($segments);
		if ($lost > 0 && $refusal === null) {
			$issues[] = new ExtractionIssue(
				ExtractionIssue::REASON_PARTIAL_SEGMENTS,
				$label . ': kept ' . count($segments) . ' of ' . $seen
					. ' ' . $noun . ' segment(s); the rest had no parseable departureLocal' . $got,
				false,
			);
		}

		if (isset($details['passengers']) && is_array($details['passengers'])) {
			$details['passengers'] = array_map(
				fn (mixed $passenger): mixed => is_array($passenger) ? $this->numbersAsStrings($passenger, ['ticketNumber']) : $passenger,
				$details['passengers'],
			);
		}
		return [
			array_replace($details, ['segments' => $segments]),
			array_replace($details, ['segments' => $followUp]),
			$refusal,
		];
	}

	/**
	 * Without the people the model made up when the email named nobody. They would
	 * join the travellers of the booking a follow-up is about.
	 *
	 * Only a flight loses an entry that says nothing: a ticket for it always names
	 * its passenger, while a train or coach ticket may be for two people unnamed.
	 *
	 * @param array<array-key, mixed> $details
	 * @return array<array-key, mixed>
	 */
	private function withoutPlaceholderNames(array $details, string $type): array {
		foreach (['passengers', 'guests'] as $list) {
			if (!is_array($details[$list] ?? null)) {
				continue;
			}
			$people = [];
			/** @psalm-suppress MixedAssignment loose JSON, passed through */
			foreach ($details[$list] as $person) {
				if (is_array($person)) {
					if ($this->isPlaceholderName($person['name'] ?? null)) {
						$person['name'] = null;
					}
					// A ticket number is still worth keeping, also without the name.
					if ($type === 'flight' && array_filter($person, static fn (mixed $value): bool => !in_array($value, [null, '', []], true)) === []) {
						continue;
					}
				}
				$people[] = $person;
			}
			$details[$list] = $people;
		}
		return $details;
	}

	private function isPlaceholderName(mixed $name): bool {
		return in_array(implode(' ', TextFold::words($this->nullableString($name) ?? '')), self::PLACEHOLDER_NAMES, true);
	}

	/**
	 * Whether a leg says enough to tell which one it is.
	 *
	 * @param array<array-key, mixed> $segment
	 */
	private function isRecognisable(array $segment): bool {
		return $this->nullableString($segment['flightNumber'] ?? null) !== null
			|| $this->nullableString($segment['serviceNumber'] ?? null) !== null
			|| ($this->nullableString($segment['origin'] ?? null) !== null && $this->nullableString($segment['destination'] ?? null) !== null);
	}

	/**
	 * `cancelled` as true or not there at all. Anything but a plain yes is left out:
	 * a leg wrongly shown as running is noticed sooner than one wrongly struck out.
	 *
	 * @param array<array-key, mixed> $segment
	 * @return array<array-key, mixed>
	 */
	private function cancelledFlag(array $segment): array {
		$isCancelled = in_array($segment['cancelled'] ?? null, [true, 1], true)
			|| in_array(strtolower($this->nullableString($segment['cancelled'] ?? null) ?? ''), ['true', '1'], true);
		unset($segment['cancelled']);
		if ($isCancelled) {
			$segment['cancelled'] = true;
		}
		return $segment;
	}

	/**
	 * The segments as a list, whatever shape they came in.
	 *
	 * A one-leg journey sometimes arrives as `"segments": { "departureLocal": … }`
	 * — one object rather than a list of one. PHP decodes that to an array as
	 * well, so iterating it walked the leg's *fields* and reported "no segments".
	 * An object whose values are all objects is read as a keyed list of legs.
	 *
	 * @return list<mixed>
	 */
	private function segmentList(mixed $value): array {
		if (!is_array($value) || $value === []) {
			return [];
		}
		if (array_is_list($value)) {
			return $value;
		}
		foreach ($value as $entry) {
			if (!is_array($entry)) {
				return [$value];
			}
		}
		return array_values($value);
	}

	/**
	 * @param array<array-key, mixed> $details
	 * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>, 2: ?ExtractionIssue} as validateSegmentedDetails()
	 */
	private function validateCarRentalDetails(array $details, string $label): array {
		$pickup = $this->asArray($details['pickup'] ?? null);
		$pickupLocal = $this->normalizeDate($pickup['local'] ?? null);
		$refusal = null;
		if ($pickupLocal === null) {
			$refusal = new ExtractionIssue(
				ExtractionIssue::REASON_MISSING_PICKUP,
				$label . ': car rental dropped — pickup.local was missing or unparseable'
					. $this->quoteRaw($pickup['local'] ?? null),
				true,
			);
		}
		$pickup['local'] = $pickupLocal;
		$details['pickup'] = $pickup;

		$dropoff = $this->asArray($details['dropoff'] ?? null);
		$dropoff['local'] = $this->normalizeDate($dropoff['local'] ?? null);
		$details['dropoff'] = $dropoff;

		return [$details, $details, $refusal];
	}

	/**
	 * @param array<array-key, mixed> $details
	 * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>, 2: ?ExtractionIssue} as validateSegmentedDetails()
	 */
	private function validateAccommodationDetails(array $details, string $label): array {
		$checkIn = $this->asArray($details['checkIn'] ?? null);
		$checkInLocal = $this->normalizeDate($checkIn['local'] ?? null);
		$refusal = null;
		if ($checkInLocal === null) {
			$refusal = new ExtractionIssue(
				ExtractionIssue::REASON_MISSING_CHECKIN,
				$label . ': accommodation dropped — checkIn.local was missing or unparseable'
					. $this->quoteRaw($checkIn['local'] ?? null),
				true,
			);
		}
		$checkIn['local'] = $checkInLocal;
		$details['checkIn'] = $checkIn;

		$checkOut = $this->asArray($details['checkOut'] ?? null);
		$checkOut['local'] = $this->normalizeDate($checkOut['local'] ?? null);
		$details['checkOut'] = $checkOut;

		return [$details, $details, $refusal];
	}

	/**
	 * Strip markdown fences and isolate the first balanced JSON object, with
	 * what the repair could not vouch for.
	 *
	 * When the response runs out before the structure closes — the observed
	 * failure mode is a reply exactly one `}` short — the unclosed containers are
	 * closed so an otherwise-correct extraction is not thrown away. Any such
	 * repair is reported in `note`; it is never done silently.
	 *
	 * - `json`: the object to decode, or null when there is none worth decoding.
	 * - `note`: what was changed, or null when nothing was.
	 * - `lost`: set when part of the response may be missing from `json` — it
	 *   was cut off below the root, or text that looked like more of it could
	 *   not be read. Bookings can be in that part, so it is never just a repair.
	 * - `refusal`: set when the response is well-formed enough to read but
	 *   ambiguous, so reading it would mean guessing (a repeated key).
	 *
	 * @return array{json: ?string, note: ?string, lost: ?string, refusal: ?string}
	 */
	public function repairJson(string $text): array {
		$none = ['json' => null, 'note' => null, 'lost' => null, 'refusal' => null];
		$text = trim($text);
		// Remove ```json ... ``` or ``` ... ``` fences if present.
		$text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
		$text = preg_replace('/\s*```$/', '', $text) ?? $text;

		$start = strpos($text, '{');
		if ($start === false) {
			return $none;
		}

		// A closer that does not match the innermost open container has two
		// readings: the model forgot the closers in between (the observed
		// failure), or this one is extra. The scan assumes the first. When that
		// ends the document early with more JSON still to come — `{flight}}` then
		// a bus — the second was right, and assuming the first would silently
		// drop every later booking. So read that closer as stray and scan again.
		/** @var list<int> $stray */
		$stray = [];
		$scan = $this->scan($text, $start, $stray);
		$lost = null;
		for ($tries = 0; $scan['complete'] && $scan['lastForced'] !== null; $tries++) {
			$rest = trim(substr($text, $scan['end'] + 1));
			if (preg_match('/^[,\]}]|[{\[]/', $rest) !== 1) {
				break;
			}
			$retry = $this->scan($text, $start, [...$stray, $scan['lastForced']]);
			if ($tries >= 5 || !$this->closesAndParses($retry)) {
				// Neither reading accounts for everything: keep what parsed, and
				// say that the rest was not read rather than pass it off as whole.
				$lost = 'text after the end of the JSON object could not be read, so bookings in it are missing';
				break;
			}
			$stray[] = $scan['lastForced'];
			$scan = $retry;
		}

		if ($scan['duplicate'] !== null) {
			return ['refusal' => 'LLM response repeats the key "' . $scan['duplicate'] . '" in one object, so which value was meant is unknown'] + $none;
		}

		$out = $scan['out'];
		$inserted = $scan['inserted'];
		if (!$scan['complete']) {
			// Cut off inside a string: closing the quote would turn a half-written
			// value into a plausible whole one, which is worse than failing.
			if ($scan['inString'] || $scan['open'] === []) {
				return $none;
			}
			// Only the root left open is a reply one `}` short; anything deeper
			// was cut off mid-list, and whatever came next never arrived.
			if (count($scan['open']) > 1) {
				$lost = 'the response ended before it was complete, so any bookings after the last one read are missing';
			}
			// Cut off between two entries: the comma promises one that never came.
			$out = preg_replace('/,\s*$/', '', $out) ?? $out;
			$out .= $this->closers($scan['open']);
			$inserted += count($scan['open']);
		}

		$removed = $scan['removed'];
		if ($inserted === 0 && $removed === 0) {
			return ['json' => $out, 'lost' => $lost] + $none;
		}

		// Only accept a repair that actually parses — one that yields
		// different-but-still-broken JSON just moves the error somewhere less
		// obvious.
		if (!is_array(json_decode($out, true))) {
			return $none;
		}

		$changes = [];
		if ($inserted > 0) {
			$changes[] = 'inserted ' . $inserted . ' missing closing character(s)';
		}
		if ($removed > 0) {
			$changes[] = 'removed ' . $removed . ' stray closing character(s)';
		}
		return ['json' => $out, 'note' => implode(', ', $changes), 'lost' => $lost, 'refusal' => null];
	}

	/**
	 * One pass over the response from its first `{`, rebuilding it as it goes;
	 * for a well-formed response the output is byte-identical to the input slice.
	 *
	 * A stack of the containers currently open, rather than a depth counter: a
	 * missing `}` is not always at the end. The observed failure closes the
	 * bookings array while a booking object is still open, so the repair has to
	 * insert that booking's `}` *before* the `]`, which a count cannot locate.
	 *
	 * Repeated keys are caught here too, because `json_decode` keeps the last
	 * value without a word: a flight under `bookings` followed by a second
	 * `"bookings": []` decoded as an email with nothing in it.
	 *
	 * @param list<int> $stray offsets of closers to drop as extra
	 * @return array{out: string, complete: bool, end: int, inString: bool, open: list<string>, inserted: int, removed: int, lastForced: ?int, duplicate: ?string}
	 */
	private function scan(string $text, int $start, array $stray): array {
		/** @var list<string> $open */
		$open = [];
		/** @var list<array<string, true>> $keys the keys seen so far, per open container */
		$keys = [];
		$out = '';
		$inserted = 0;
		$removed = 0;
		$lastForced = null;
		$duplicate = null;
		$complete = false;
		$inString = false;
		$escaped = false;
		$stringStart = 0;
		$lastString = null;
		$length = strlen($text);

		for ($i = $start; $i < $length; $i++) {
			$char = $text[$i];

			if ($inString) {
				$out .= $char;
				if ($escaped) {
					$escaped = false;
				} elseif ($char === '\\') {
					$escaped = true;
				} elseif ($char === '"') {
					$inString = false;
					$lastString = substr($text, $stringStart, $i - $stringStart + 1);
				}
				continue;
			}

			if ($char === '"') {
				$out .= $char;
				$inString = true;
				$stringStart = $i;
				continue;
			}

			if ($char === ':' && $lastString !== null && end($open) === '{') {
				// As written: a model does not spell one key two ways.
				$key = substr($lastString, 1, -1);
				$depth = count($keys) - 1;
				if (isset($keys[$depth][$key])) {
					$duplicate ??= $key;
				}
				$keys[$depth][$key] = true;
			}
			if (!ctype_space($char)) {
				$lastString = null;
			}

			if ($char === '{' || $char === '[') {
				$out .= $char;
				$open[] = $char;
				$keys[] = [];
				continue;
			}

			if ($char !== '}' && $char !== ']') {
				$out .= $char;
				continue;
			}

			$expected = $char === '}' ? '{' : '[';
			if (in_array($i, $stray, true) || !in_array($expected, $open, true)) {
				// A closer with nothing to match: drop it rather than unbalance
				// everything after it.
				$removed++;
				continue;
			}
			// Close whatever the model forgot to close before this one.
			if (end($open) !== $expected) {
				$lastForced = $i;
			}
			while (end($open) !== $expected) {
				$out .= $this->closers([array_pop($open)]);
				array_pop($keys);
				$inserted++;
			}
			array_pop($open);
			array_pop($keys);
			$out .= $char;
			if ($open === []) {
				$complete = true;
				break;
			}
		}

		return [
			'out' => $out,
			'complete' => $complete,
			'end' => $i,
			'inString' => $inString,
			'open' => $open,
			'inserted' => $inserted,
			'removed' => $removed,
			'lastForced' => $lastForced,
			'duplicate' => $duplicate,
		];
	}

	/**
	 * Whether a scan's output, closed where it stopped, is JSON.
	 *
	 * @param array{out: string, complete: bool, inString: bool, open: list<string>, ...} $scan
	 */
	private function closesAndParses(array $scan): bool {
		if ($scan['inString']) {
			return false;
		}
		return is_array(json_decode($scan['out'] . ($scan['complete'] ? '' : $this->closers($scan['open'])), true));
	}

	/**
	 * The closers for these open containers, innermost first.
	 *
	 * @param list<string> $open
	 */
	private function closers(array $open): string {
		$closers = '';
		foreach (array_reverse($open) as $opener) {
			$closers .= $opener === '{' ? '}' : ']';
		}
		return $closers;
	}

	/**
	 * Normalize a loose date string to local wall-clock 'Y-m-d\TH:i:s', or null.
	 */
	public function normalizeDate(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		// Models often append ISO decoration they were not asked for: fractional
		// seconds, `Z`, a numeric offset. Each is dropped and the wall-clock part
		// kept exactly as written — no conversion (V8) — because rejecting it
		// cost the leg, and a one-leg flight its booking.
		if (preg_match('/^(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?)(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/i', $value, $m) === 1) {
			$value = $m[1];
		}
		foreach (self::ACCEPTED_DATE_FORMATS as $format) {
			$dt = \DateTimeImmutable::createFromFormat('!' . $format, $value);
			$errors = \DateTimeImmutable::getLastErrors();
			if ($dt !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
				return $dt->format('Y-m-d\TH:i:s');
			}
		}
		return null;
	}

	/**
	 * When a booking starts and ends, going by its details. A journey starts at its
	 * first departure, and a cancelled leg counts as much as any other.
	 *
	 * @param array<array-key, mixed> $details
	 * @return array{0: ?string, 1: ?string}
	 */
	public function span(string $type, array $details): array {
		if (in_array($type, self::SEGMENTED_TYPES, true)) {
			$departures = [];
			$arrivals = [];
			/** @psalm-suppress MixedAssignment loose JSON */
			foreach ($this->asArray($details['segments'] ?? null) as $segment) {
				$departure = is_array($segment) ? $this->normalizeDate($segment['departureLocal'] ?? null) : null;
				if (!is_array($segment) || $departure === null) {
					continue;
				}
				$departures[] = $departure;
				$arrival = $this->normalizeDate($segment['arrivalLocal'] ?? null);
				if ($arrival !== null) {
					$arrivals[] = $arrival;
				}
			}
			// An arrival can only end it: a date-only arrival reads as midnight, so
			// letting arrivals into the start made a 22:00 departure begin at 00:00
			// the same day.
			return [$this->minDate($departures), $this->maxDate([...$departures, ...$arrivals])];
		}
		[$first, $last] = $type === 'car_rental' ? ['pickup', 'dropoff'] : ['checkIn', 'checkOut'];
		$start = $this->normalizeDate($this->asArray($details[$first] ?? null)['local'] ?? null);
		return [$start, $this->normalizeDate($this->asArray($details[$last] ?? null)['local'] ?? null) ?? $start];
	}

	/**
	 * Smallest of a set of normalized (lexically sortable) date strings, or null.
	 *
	 * @param list<string> $dates
	 */
	private function minDate(array $dates): ?string {
		if ($dates === []) {
			return null;
		}
		return min($dates);
	}

	/**
	 * Largest of a set of normalized (lexically sortable) date strings, or null.
	 *
	 * @param list<string> $dates
	 */
	private function maxDate(array $dates): ?string {
		if ($dates === []) {
			return null;
		}
		return max($dates);
	}

	/**
	 * Identify a booking in an issue message using whatever the model gave us,
	 * so a log line points at a specific booking rather than "one of them".
	 *
	 * @param array<array-key, mixed> $raw
	 */
	private function label(array $raw): string {
		$title = $this->nullableString($raw['title'] ?? null)
			?? $this->nullableString($raw['booking_reference'] ?? null)
			?? $this->nullableString($raw['confirmation_number'] ?? null);
		return $title === null ? '(untitled booking)' : '"' . $title . '"';
	}

	/**
	 * Echo back the unusable raw date so the log shows what the model actually
	 * emitted — that string is the thing you tune the prompt against.
	 */
	private function quoteRaw(mixed $value): string {
		if (!is_string($value) || trim($value) === '') {
			return '';
		}
		return ' (got "' . trim($value) . '")';
	}

	/**
	 * An identifier the model may have written as a JSON number. An all-digit
	 * reference without its quotes decodes to an int (or, past PHP_INT_MAX, a
	 * string, given JSON_BIGINT_AS_STRING), and it is the same reference either
	 * way. It used to come back null with no issue raised, and with both
	 * identifiers gone BookingMatcher could no longer see that two bookings'
	 * references differed. A float is not an identifier: it has lost digits
	 * or never was one.
	 */
	private function identifier(mixed $value): ?string {
		return is_int($value) ? (string)$value : $this->nullableString($value);
	}

	/**
	 * As identifier(), for identifier fields inside `details`, which passes
	 * unknown values through: a numeric one becomes its string, anything else
	 * — including a missing field — is left exactly as it was.
	 *
	 * @param array<array-key, mixed> $item
	 * @param list<string> $fields
	 * @return array<array-key, mixed>
	 */
	private function numbersAsStrings(array $item, array $fields): array {
		foreach ($fields as $field) {
			if (isset($item[$field]) && is_int($item[$field])) {
				$item[$field] = (string)$item[$field];
			}
		}
		return $item;
	}

	/** A raw value for an issue's text: quoted when there was one. */
	private function rawValue(mixed $value): string {
		if (is_string($value) && trim($value) !== '') {
			return '"' . trim($value) . '"';
		}
		return $value === null ? 'no departureLocal' : 'a ' . get_debug_type($value) . ' departureLocal';
	}

	private function nullableString(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private function asArray(mixed $value): array {
		return is_array($value) ? $value : [];
	}

	private function nullableFloat(mixed $value): ?float {
		if (is_int($value) || is_float($value)) {
			return (float)$value;
		}
		if (is_string($value) && is_numeric($value)) {
			return (float)$value;
		}
		return null;
	}
}
