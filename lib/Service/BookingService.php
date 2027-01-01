<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Db\Booking;
use OCA\TravelManager\Db\BookingMapper;
use OCA\TravelManager\Db\BookingUpdateMapper;
use OCA\TravelManager\Db\ColumnText;
use OCA\TravelManager\Db\Trip;
use OCA\TravelManager\Db\TripMapper;
use OCA\TravelManager\Service\Dto\AppliedExtraction;
use OCA\TravelManager\Service\Dto\BookingListQuery;
use OCA\TravelManager\Service\Dto\BookingMatch;
use OCA\TravelManager\Service\Dto\BookingSummary;
use OCA\TravelManager\Service\Dto\ExtractedBooking;
use OCA\TravelManager\Service\Dto\ExtractedUpdate;
use OCA\TravelManager\Service\Dto\ExtractionIssue;
use OCA\TravelManager\Service\Dto\MatchCandidate;
use OCA\TravelManager\Service\Dto\RelatedBooking;
use OCA\TravelManager\Service\Dto\TripFacts;
use OCA\TravelManager\Service\Dto\TripSummary;
use OCA\TravelManager\Service\Dto\UndatedBooking;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Canonical store operations for bookings and trips. Every method is scoped by
 * user id. Persists LLM extractions as drafts, deduplicating a second email
 * about a booking the user already has — see BookingMatcher for the rules and
 * why the old (type, provider, reference) key was not enough. Type-specific
 * structure is stored verbatim as JSON in the booking's `details` column.
 */
class BookingService {
	/**
	 * How far either side of an incoming booking's start date to look for the
	 * booking it might duplicate. Wide enough that a reminder email quoting a
	 * bare date, or a model that read the wrong one of two dates in a
	 * confirmation, still lands on the original; narrow enough that a whole
	 * season of travel is not a candidate. Only ever widens the *candidate* set
	 * — BookingMatcher still has to find agreeing evidence.
	 */
	private const MATCH_WINDOW_DAYS = 14;

	public function __construct(
		private BookingMapper $bookingMapper,
		private TripMapper $tripMapper,
		private BookingUpdateMapper $updateMapper,
		private BookingUpdateService $updateService,
		private BookingMatcher $matcher,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Persist a set of extracted bookings for one source message.
	 *
	 * A booking the matcher recognises as one the user already has is not changed
	 * here. What the email says about it becomes an update the user can apply, see
	 * BookingUpdateService, and the match is reported back.
	 * A booking that merely *resembles* one is stored and reported: suppressing
	 * it would be the only irreversible mistake available here.
	 *
	 * An undated booking is never stored. It belongs to one the user has, or it is
	 * reported: as a follow-up that matched nothing when the model called it a
	 * change or a cancellation, else as a booking that could not be read.
	 *
	 * @param ExtractedBooking[] $bookings
	 * @param list<UndatedBooking> $undated
	 */
	public function applyExtraction(string $userId, string $messageId, array $bookings, array $undated = []): AppliedExtraction {
		$created = 0;
		/** @var list<RelatedBooking> $related */
		$related = [];
		// Bookings this call has just written. They are not candidates for the
		// ones after them: the model has just said these are separate bookings,
		// and an outward and a return sharing an order number were otherwise
		// matched against each other — the second suppressed as a "second email"
		// about the first, from the very same email. A duplicate draft the user
		// can discard is recoverable; a suppressed booking is not.
		/** @var list<int> $createdIds */
		$createdIds = [];
		/** @var list<ExtractionIssue> $issues */
		$issues = [];
		/** @var list<string> $unmatched */
		$unmatched = [];
		/** @var array<int, non-empty-list<ExtractedUpdate>> $said */
		$said = [];
		$this->db->beginTransaction();
		try {
			$this->updateService->withdraw($userId, $messageId);
			foreach ($bookings as $extracted) {
				$match = $this->matcher->match($extracted, $this->findCandidates($userId, $extracted, $createdIds));
				if ($match !== null && $match->decisive) {
					$related[] = $this->report($match, $extracted);
					$said[$match->candidate->id][] = ExtractedUpdate::of($extracted);
					continue;
				}
				$createdIds[] = $this->insertBooking($userId, $messageId, $extracted, $this->duplicateGroupFor($userId, $match));
				$created++;
				if ($match !== null) {
					$related[] = $this->report($match, $extracted);
				}
			}
			foreach ($undated as $entry) {
				$match = $this->matcher->match($entry->booking, $this->findCandidates($userId, $entry->booking, $createdIds));
				if ($match !== null && $match->decisive) {
					$related[] = $this->report($match, $entry->booking);
					$said[$match->candidate->id][] = ExtractedUpdate::of($entry->booking);
				} elseif ($entry->booking->status === 'confirmed') {
					$issues[] = $entry->issue;
				} else {
					$unmatched[] = $this->describeUnmatched($entry->booking, $match);
				}
			}
			$proposed = $this->updateService->propose($userId, $messageId, $said);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return new AppliedExtraction($created, $related, $issues, $unmatched, $proposed);
	}

	/**
	 * Existing bookings this extraction might be a second email about.
	 *
	 * The identifiers go in raw as well as normalised: the column holds whatever
	 * the model wrote, so a literal hit needs the raw form, while the normalised
	 * form catches the same reference typed with different punctuation.
	 *
	 * @param list<int> $exclude bookings written earlier in the same call
	 * @return list<MatchCandidate>
	 */
	private function findCandidates(string $userId, ExtractedBooking $extracted, array $exclude = []): array {
		// Compared normalised, as the matcher compares them: the columns hold
		// what the model wrote, so `ES867-772 590` stored would never equal an
		// incoming `es867772590` in SQL, and a rebooking that moved the dates
		// out of the window became a second draft. An identifier too short or
		// generic to normalise is no evidence the matcher would use either.
		$incoming = $this->matcher->identifierSet($extracted->bookingReference, $extracted->confirmationNumber);
		$ids = [];
		if ($incoming !== []) {
			foreach ($this->bookingMapper->findIdentifiers($userId, $extracted->type) as $id => [$reference, $confirmation]) {
				if (array_intersect($incoming, $this->matcher->identifierSet($reference, $confirmation)) !== []) {
					$ids[] = $id;
				}
			}
		}

		$rows = $this->bookingMapper->findMatchCandidates(
			$userId,
			$extracted->type,
			$this->toDateTime($extracted->startDate),
			self::MATCH_WINDOW_DAYS,
			$ids,
		);

		$rows = array_filter($rows, static fn (Booking $booking): bool => !in_array($booking->getId(), $exclude, true));

		return array_values(array_map(
			static fn (Booking $booking): MatchCandidate => new MatchCandidate(
				$booking->getId(),
				$booking->getType(),
				$booking->getProvider(),
				$booking->getBookingReference(),
				$booking->getConfirmationNumber(),
				$booking->decodedDetails(),
				$booking->getStartDate()?->format('Y-m-d\TH:i:s'),
				$booking->getReviewState(),
				$booking->getDuplicateGroupId(),
			),
			$rows,
		));
	}

	/**
	 * The group a booking we are about to store should join, given the
	 * resemblance the matcher found — or null when it found none.
	 *
	 * Joins the candidate's existing group if it has one, so a third email lands
	 * with the other two rather than starting a rival pair. Otherwise the two of
	 * them become a new group named after the **older** booking's id: no sequence
	 * or side table, and the name stays valid even if that booking is purged.
	 *
	 * This is the one field an incoming email may write onto an *existing*
	 * booking. It is not extracted data — no column the email described is
	 * touched, and `review_state` least of all — it is the app's own bookkeeping
	 * about a pair, and it has to be on both of them or neither can show it.
	 */
	private function duplicateGroupFor(string $userId, ?BookingMatch $match): ?int {
		if ($match === null) {
			return null;
		}
		$existing = $match->candidate->duplicateGroupId;
		if ($existing !== null) {
			return $existing;
		}
		$this->bookingMapper->setDuplicateGroup($userId, $match->candidate->id, $match->candidate->id);
		return $match->candidate->id;
	}

	/**
	 * @param ?int $duplicateGroupId the group of maybe-duplicates to store it in,
	 *                               so both sides of the resemblance can show it
	 */
	private function insertBooking(string $userId, string $messageId, ExtractedBooking $extracted, ?int $duplicateGroupId): int {
		$now = $this->timeFactory->getDateTime();
		$booking = new Booking();
		$booking->setUserId($userId);
		$booking->setType($extracted->type);
		$booking->setStatus($extracted->status === 'cancelled' || self::isEveryLegCancelled($extracted->details) ? Booking::STATUS_CANCELLED : Booking::STATUS_ACTIVE);
		$booking->setReviewState(Booking::REVIEW_DRAFT);
		$booking->setCreatedAt($now);
		$booking->setUpdatedAt($now);
		// The model's strings are fitted to their columns rather than refused: an
		// over-long title is no reason to lose the booking, and failing the insert
		// marked the email failed on every retry.
		$booking->setProvider(ColumnText::fit($extracted->provider));
		$booking->setBookingReference(ColumnText::fit($extracted->bookingReference));
		$booking->setConfirmationNumber(ColumnText::fit($extracted->confirmationNumber));
		$booking->setTitle(ColumnText::fit($extracted->title));
		$booking->setSourceMessageId($messageId);
		$booking->setDuplicateGroupId($duplicateGroupId);
		$booking->setConfidence($extracted->confidence);
		$encodedDetails = json_encode($extracted->details);
		$booking->setDetails($encodedDetails === false ? null : $encodedDetails);
		$booking->setStartDate($this->toDateTime($extracted->startDate));
		$booking->setEndDate($this->toDateTime($extracted->endDate));
		return $this->bookingMapper->insert($booking)->getId();
	}

	/**
	 * @param array<array-key, mixed> $details
	 */
	private static function isEveryLegCancelled(array $details): bool {
		$legs = $details['segments'] ?? null;
		if (!is_array($legs) || $legs === []) {
			return false;
		}
		return array_filter($legs, static fn (mixed $leg): bool => !is_array($leg) || ($leg['cancelled'] ?? null) !== true) === [];
	}

	/** Says which reference was looked for, as that is what to check the original by. */
	private function describeUnmatched(ExtractedBooking $extracted, ?BookingMatch $match): string {
		$line = 'This email ' . ($extracted->status === 'cancelled' ? 'cancels' : 'changes') . ' a booking with reference '
			. implode(' / ', array_unique(array_filter([$extracted->bookingReference, $extracted->confirmationNumber])));
		if ($match === null) {
			return $line . ', and you have none with it.';
		}
		return $line . '. That may be booking #' . (string)$match->candidate->id . ', but it is not certain: ' . $match->evidence . '.';
	}

	private function report(BookingMatch $match, ExtractedBooking $extracted): RelatedBooking {
		return new RelatedBooking(
			$match->candidate->id,
			$this->describeRelated($match, $extracted),
			$match->reason,
			$match->decisive,
		);
	}

	/**
	 * Explain what this email matched, and on what evidence. What came of it is not
	 * said for a sure match: that is read from its update, as it changes later.
	 */
	private function describeRelated(BookingMatch $match, ExtractedBooking $extracted): string {
		$existing = $match->candidate;
		$label = $extracted->title ?? $extracted->bookingReference ?? $extracted->type;
		$named = 'the existing booking #' . (string)$existing->id
			. ' (' . $existing->type . ', ' . ($existing->bookingReference ?? 'no reference')
			. ', ' . $existing->reviewState . ')';

		if (!$match->decisive) {
			return '"' . $label . '" may duplicate ' . $named . ' — ' . $match->evidence
				. '. It was saved as a new draft rather than dropped; discard whichever is wrong.';
		}

		return '"' . $label . '" matches ' . $named . ' on ' . $match->evidence . '.';
	}

	/* --------------------------------------------------------------- reads */

	/**
	 * One page of bookings, and how many match in all.
	 *
	 * @return array{items: list<BookingSummary>, total: int}
	 */
	public function listBookings(string $userId, BookingListQuery $query): array {
		return [
			'items' => $this->bookingMapper->findPage($userId, $query),
			'total' => $this->bookingMapper->countMatching($userId, $query),
		];
	}

	public function countBookings(string $userId, string $filter): int {
		return $this->bookingMapper->countMatching($userId, new BookingListQuery($filter));
	}

	/**
	 * @return list<string>
	 */
	public function bookingTypes(string $userId): array {
		return $this->bookingMapper->findTypes($userId);
	}

	/**
	 * @return list<BookingSummary>
	 */
	public function bookingsFromMessage(string $userId, string $messageId): array {
		return $this->bookingMapper->findSummariesBySourceMessage($userId, $messageId);
	}

	/**
	 * @param list<int> $ids
	 * @return list<BookingSummary> those that still exist
	 */
	public function bookingsByIds(string $userId, array $ids): array {
		return $this->bookingMapper->findSummariesByIds($userId, $ids);
	}

	/**
	 * The other live bookings these may be the same as. A booking the user has
	 * put away is compared with nothing: the question is answered.
	 *
	 * @param list<Booking> $bookings
	 * @return list<BookingSummary>
	 */
	public function possibleDuplicates(string $userId, array $bookings): array {
		/** @var array<int, list<int>> $askedByGroup */
		$askedByGroup = [];
		foreach ($bookings as $booking) {
			$group = $booking->getDuplicateGroupId();
			if ($group !== null && !in_array($booking->getReviewState(), [Booking::REVIEW_DISCARDED, Booking::REVIEW_ARCHIVED], true)) {
				$askedByGroup[$group][] = $booking->getId();
			}
		}
		// A booking is not its own duplicate, but two of those asked about can be
		// each other's, and then both belong in the answer.
		$alone = [];
		foreach ($askedByGroup as $ids) {
			if (count($ids) === 1) {
				$alone[] = $ids[0];
			}
		}
		return $this->bookingMapper->findLiveGroupMembers($userId, array_keys($askedByGroup), $alone);
	}

	public function getBooking(string $userId, int $bookingId): Booking {
		return $this->bookingMapper->find($bookingId, $userId);
	}

	/* --------------------------------------------------------- review state */

	/**
	 * Move a booking to a review state (see Booking::REVIEW_STATES).
	 *
	 * Discarding and archiving are soft: the row is kept, so the user can undo
	 * and so a later email about the same booking cannot resurrect it as a fresh
	 * draft. Use purge() to delete a booking for good.
	 *
	 * **Discarding also unlinks the booking from its trip.** Discarding says the
	 * booking is wrong, and a trip is a grouping of travel that is real — leaving
	 * it filed would keep a rejected booking feeding the trip's derived dates and
	 * type lozenges. Archiving deliberately does *not* unlink: it says the travel
	 * happened and is done with, which is precisely when it belongs to its trip.
	 * The link is not restored by a later Restore — the row remembers no previous
	 * trip, and re-filing is one click from the Trip button.
	 *
	 * @throws \InvalidArgumentException on an unknown review state
	 */
	public function setReviewState(string $userId, int $bookingId, string $reviewState): Booking {
		if (!in_array($reviewState, Booking::REVIEW_STATES, true)) {
			throw new \InvalidArgumentException('Unknown review state: ' . $reviewState);
		}
		$booking = $this->bookingMapper->find($bookingId, $userId);
		$booking->setReviewState($reviewState);
		if ($reviewState === Booking::REVIEW_CONFIRMED && $booking->getConfirmedAt() === null) {
			$booking->setConfirmedAt($this->timeFactory->getDateTime());
		}
		if ($reviewState === Booking::REVIEW_DISCARDED) {
			$booking->setTripId(null);
		}
		$booking->setUpdatedAt($this->timeFactory->getDateTime());
		return $this->bookingMapper->update($booking);
	}

	/**
	 * Delete a booking for good. Unlike discarding, this leaves no tombstone, so
	 * a later email about the same booking will re-create it as a draft. What
	 * other emails said about it goes with it.
	 */
	public function purge(string $userId, int $bookingId): void {
		$booking = $this->bookingMapper->find($bookingId, $userId);
		$groupId = $booking->getDuplicateGroupId();
		$this->inTransaction(function () use ($booking, $userId, $groupId): void {
			$this->bookingMapper->delete($booking);
			$this->updateMapper->deleteForBooking($userId, $booking->getId());
			if ($groupId !== null) {
				$this->tidyDuplicateGroup($userId, $groupId);
			}
		});
		if ($groupId !== null) {
			$this->tidyDuplicateGroup($userId, $groupId);
		}
	}

	/**
	 * Answer the duplicate question with "no" for one booking: take it out of its
	 * group and leave the rest of the group intact.
	 *
	 * One member leaving is the whole reason this is a group rather than a pair
	 * of pointers. Saying "this one is not the same as those" must not also
	 * un-say what the others still claim about each other — which is exactly what
	 * the old edge model did when you dismissed from the wrong side.
	 *
	 * Deliberately not a review transition: the two state axes stay orthogonal,
	 * and this is neither a fact about the booking nor a decision about keeping
	 * it. Not recoverable either — re-running the source message is what brings
	 * the flag back.
	 */
	public function leaveDuplicateGroup(string $userId, int $bookingId): void {
		$booking = $this->bookingMapper->find($bookingId, $userId);
		$groupId = $booking->getDuplicateGroupId();
		if ($groupId === null) {
			return;
		}
		$booking->setDuplicateGroupId(null);
		$booking->setUpdatedAt($this->timeFactory->getDateTime());
		$this->inTransaction(function () use ($booking, $userId, $groupId): void {
			$this->bookingMapper->update($booking);
			$this->tidyDuplicateGroup($userId, $groupId);
		});
		$this->tidyDuplicateGroup($userId, $groupId);
	}

	/**
	 * A group of one claims nothing, so clear it rather than leaving a value
	 * behind that reads like a flag in the database and shows as nothing in the
	 * UI. Callers pass the group a booking has just left or been deleted from.
	 *
	 * Callers run it twice: inside the transaction that removed the member, so
	 * no crash can separate the two writes, and again after the commit. The
	 * second is for concurrency, which the transaction makes worse rather than
	 * better: two members of a three-member group leaving at once each count
	 * the other as still present, since neither sees the other's uncommitted
	 * write, and neither dissolves the one left. Whichever commits second then
	 * sees both on its second count.
	 */
	private function tidyDuplicateGroup(string $userId, int $groupId): void {
		$members = $this->bookingMapper->duplicateGroupMemberIds($userId, $groupId, 2);
		if (count($members) === 1) {
			$this->bookingMapper->clearDuplicateGroupOf($userId, $members[0], $groupId);
		}
	}

	/**
	 * @param callable(): void $work
	 */
	private function inTransaction(callable $work): void {
		$this->db->beginTransaction();
		try {
			$work();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Apply user edits to a draft booking's own fields. An update that says no more
	 * than what was typed has then nothing left to change.
	 *
	 * @param array{title?:string,provider?:string,bookingReference?:string,confirmationNumber?:string} $values
	 * @throws \InvalidArgumentException when a value is longer than its column
	 */
	public function updateBookingFields(string $userId, int $bookingId, array $values): Booking {
		// What the user typed is refused rather than cut: shortening it silently
		// would save something they did not enter.
		foreach (['title', 'provider', 'bookingReference', 'confirmationNumber'] as $field) {
			if (array_key_exists($field, $values) && !ColumnText::fits($values[$field])) {
				throw new \InvalidArgumentException(self::tooLong($field));
			}
		}
		$this->inTransaction(function () use ($userId, $bookingId, $values): void {
			$this->writeBookingFields($this->updateService->lock($userId, $bookingId), $values);
			$this->updateService->refresh($userId, $bookingId);
		});
		return $this->bookingMapper->find($bookingId, $userId);
	}

	/**
	 * @param array{title?:string,provider?:string,bookingReference?:string,confirmationNumber?:string} $values
	 */
	private function writeBookingFields(Booking $booking, array $values): void {
		if (array_key_exists('title', $values)) {
			$booking->setTitle($values['title']);
		}
		if (array_key_exists('provider', $values)) {
			$booking->setProvider($values['provider']);
		}
		if (array_key_exists('bookingReference', $values)) {
			$booking->setBookingReference($values['bookingReference']);
		}
		if (array_key_exists('confirmationNumber', $values)) {
			$booking->setConfirmationNumber($values['confirmationNumber']);
		}
		$booking->setUpdatedAt($this->timeFactory->getDateTime());
		$this->bookingMapper->update($booking);
	}

	/* ------------------------------------------------------------- trips */

	/**
	 * @return list<TripSummary>
	 */
	public function listTrips(string $userId): array {
		$facts = $this->bookingMapper->findTripFacts($userId);
		return array_values(array_map(
			static fn (Trip $trip): TripSummary => new TripSummary($trip, $facts[$trip->getId()] ?? new TripFacts()),
			$this->tripMapper->findAllForUser($userId),
		));
	}

	/**
	 * @throws DoesNotExistException when the trip is not the user's
	 */
	public function getTrip(string $userId, int $tripId): TripSummary {
		$trip = $this->tripMapper->find($tripId, $userId);
		return new TripSummary($trip, $this->bookingMapper->findTripFacts($userId, $tripId)[$tripId] ?? new TripFacts());
	}

	/**
	 * @return list<BookingSummary> in travel order
	 */
	public function bookingsOfTrip(string $userId, int $tripId): array {
		return $this->bookingMapper->findSummariesByTrip($userId, $tripId);
	}

	/**
	 * @throws \InvalidArgumentException when the type or colour is not one we
	 *                                   store, or the name is too long
	 */
	public function createTrip(string $userId, string $name, ?string $notes = null, ?string $type = null, ?string $color = null): Trip {
		if (!ColumnText::fits($name)) {
			throw new \InvalidArgumentException(self::tooLong('name'));
		}
		$now = $this->timeFactory->getDateTime();
		$trip = new Trip();
		$trip->setUserId($userId);
		$trip->setName($name);
		$trip->setNotes($notes);
		$trip->setType($this->validTripType($type));
		$trip->setColor($this->validColor($color));
		$trip->setCreatedAt($now);
		$trip->setUpdatedAt($now);
		return $this->tripMapper->insert($trip);
	}

	/**
	 * Update a trip's user-entered fields.
	 *
	 * Keys absent from $values are left alone; a key present with null **clears**
	 * the field, which is how the colour picker's "clear" and an unset type get
	 * through. That is why this takes an array rather than nullable parameters —
	 * with those, "not supplied" and "clear it" are the same value.
	 *
	 * @param array{name?:string,notes?:string,type?:string|null,color?:string|null} $values
	 * @throws \InvalidArgumentException when the type or colour is not one we
	 *                                   store, or the name is too long
	 */
	public function updateTrip(string $userId, int $tripId, array $values): Trip {
		if (array_key_exists('name', $values) && !ColumnText::fits($values['name'])) {
			throw new \InvalidArgumentException(self::tooLong('name'));
		}
		$trip = $this->tripMapper->find($tripId, $userId);
		if (array_key_exists('name', $values)) {
			$trip->setName($values['name']);
		}
		if (array_key_exists('notes', $values)) {
			$trip->setNotes($values['notes']);
		}
		if (array_key_exists('type', $values)) {
			$trip->setType($this->validTripType($values['type']));
		}
		if (array_key_exists('color', $values)) {
			$trip->setColor($this->validColor($values['color']));
		}
		$trip->setUpdatedAt($this->timeFactory->getDateTime());
		return $this->tripMapper->update($trip);
	}

	private static function tooLong(string $field): string {
		return 'The ' . $field . ' must be at most ' . ColumnText::VARCHAR . ' characters.';
	}

	/**
	 * An empty string means "no type", so clearing one does not have to be a
	 * separate request shape from setting one.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function validTripType(?string $type): ?string {
		if ($type === null || $type === '') {
			return null;
		}
		if (!in_array($type, Trip::TYPES, true)) {
			throw new \InvalidArgumentException('Unknown trip type: ' . $type);
		}
		return $type;
	}

	/**
	 * Colours are stored exactly as CSS and NcColorPicker use them, so the only
	 * thing to check is that it *is* that form — this value ends up interpolated
	 * into a style attribute.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function validColor(?string $color): ?string {
		if ($color === null || $color === '') {
			return null;
		}
		if (preg_match('/^#[0-9a-fA-F]{6}$/', $color) !== 1) {
			throw new \InvalidArgumentException('Colour must be #rrggbb: ' . $color);
		}
		return strtolower($color);
	}

	public function deleteTrip(string $userId, int $tripId): void {
		$trip = $this->tripMapper->find($tripId, $userId);
		// Unlink member bookings rather than deleting them.
		foreach ($this->bookingMapper->findByTrip($userId, $tripId) as $booking) {
			$booking->setTripId(null);
			$this->bookingMapper->update($booking);
		}
		$this->tripMapper->delete($trip);
	}

	/**
	 * Link (or, with $tripId === null, unlink) a booking to a trip.
	 *
	 * @throws DoesNotExistException when booking or trip is not owned by the user
	 */
	public function assignBookingToTrip(string $userId, int $bookingId, ?int $tripId): Booking {
		$booking = $this->bookingMapper->find($bookingId, $userId);
		if ($tripId !== null) {
			// Only a booking you have decided to keep can be filed. A trip is a
			// grouping of real travel, and a draft is an extraction nobody has
			// vouched for yet — grouping those would put unreviewed guesses into
			// the trip's derived dates and type lozenges. Unlinking (null) stays
			// open to any state, so a booking can always be taken back out.
			if ($booking->getReviewState() !== Booking::REVIEW_CONFIRMED) {
				throw new \InvalidArgumentException(
					'Only confirmed bookings can be linked to a trip; this one is ' . $booking->getReviewState(),
				);
			}
			// Verifies ownership; throws if the trip is not the user's.
			$this->tripMapper->find($tripId, $userId);
		}
		$booking->setTripId($tripId);
		$booking->setUpdatedAt($this->timeFactory->getDateTime());
		return $this->bookingMapper->update($booking);
	}

	/* ------------------------------------------------------------- helpers */

	private function toDateTime(?string $value): ?\DateTime {
		if ($value === null) {
			return null;
		}
		$dt = \DateTime::createFromFormat('Y-m-d\TH:i:s', $value);
		return $dt === false ? null : $dt;
	}
}
