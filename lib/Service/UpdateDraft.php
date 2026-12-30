<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Service\Dto\BookingState;
use OCA\TravelManager\Service\Dto\UpdateChange;

/**
 * A booking while {@see UpdatePlanner} works out what an email makes of it. Pure.
 *
 * The planner writes the new values here and the changes are read off at the end,
 * against the booking as it was. That way several entries of one email add up to
 * one set of changes, with every path in the same coordinates.
 *
 * @psalm-suppress MixedAssignment the details are loose JSON, checked where they are used
 */
final class UpdateDraft {
	public string $status;
	public ?string $provider;
	public ?string $bookingReference;
	public ?string $confirmationNumber;

	/** @var array<array-key, mixed> all but the legs, which are in $legs */
	public array $details;

	/**
	 * @var list<array{leg: mixed, from: ?int, block: ?int}> `from` is the leg's
	 *                                                       position on the booking, `block` the
	 *                                                       replacement it came in with; neither
	 *                                                       means it is added
	 */
	public array $legs = [];

	/** @var list<array{first: int, last: int}> */
	public array $blocks = [];

	/** False when the stored legs are not a list, so nothing can be said of them. */
	public readonly bool $legsReadable;

	/** @var list<UpdateChange> */
	public array $replaced = [];

	/** @var list<string> */
	public array $notes = [];

	public bool $legsNotPlaced = false;

	/** @var list<array{said: string, known: string}> what the booking calls the people the email names */
	public array $names = [];

	/** When the booking was cancelled, if it is. */
	private ?string $cancelledAt;

	public function __construct(
		public readonly BookingState $before,
		private ?string $sentAt,
		public readonly FieldAges $ages,
	) {
		$this->status = $before->status;
		$this->provider = $before->provider;
		$this->bookingReference = $before->bookingReference;
		$this->confirmationNumber = $before->confirmationNumber;
		$this->details = $before->details;
		unset($this->details['segments']);
		$legs = $before->details['segments'] ?? [];
		$this->legsReadable = is_array($legs) && array_is_list($legs);
		foreach ($this->legsReadable && is_array($legs) ? array_values($legs) : [] as $i => $leg) {
			$this->legs[] = ['leg' => $leg, 'from' => $i, 'block' => null];
		}
		$this->cancelledAt = $before->status === 'cancelled' ? $ages->of('status') : null;
	}

	/**
	 * Whether the email may make this change, or a newer one has decided it. One
	 * that may not is kept, to be shown.
	 *
	 * @param string|null $age how old the current value is; null when there is none,
	 *                         or when nothing newer can have set it
	 */
	public function allows(string $kind, string $path, mixed $before, mixed $after, ?string $age): bool {
		if ($this->sentAt === null) {
			return true;
		}
		// An email from before the cancellation has nothing left to say, not even
		// about what is missing.
		$decidedAt = $this->cancelledAt !== null && $this->sentAt < $this->cancelledAt ? $this->cancelledAt : $age;
		if ($decidedAt === null || $this->sentAt >= $decidedAt) {
			return true;
		}
		$change = new UpdateChange($kind, $path, $before, $after, $decidedAt);
		foreach ($this->replaced as $known) {
			if ($known->path === $path && LegLayout::same($known->after, $after)) {
				return false;
			}
		}
		$this->replaced[] = $change;
		return false;
	}

	public function setLeg(int $position, mixed $leg): void {
		$legs = $this->legs;
		if (isset($legs[$position])) {
			$legs[$position]['leg'] = $leg;
			$this->legs = array_values($legs);
		}
	}

	/**
	 * What differs from the booking as it was.
	 *
	 * @return list<UpdateChange>
	 */
	public function changes(): array {
		$before = $this->before;
		$changes = [];
		if ($this->status !== $before->status) {
			$changes[] = new UpdateChange(UpdateChange::CANCEL_BOOKING, 'status', $before->status, $this->status);
		}
		foreach ([
			'provider' => [$before->provider, $this->provider],
			'bookingReference' => [$before->bookingReference, $this->bookingReference],
			'confirmationNumber' => [$before->confirmationNumber, $this->confirmationNumber],
		] as $path => [$old, $new]) {
			if ($old !== $new) {
				$changes[] = new UpdateChange(UpdateChange::FIELD, $path, $old, $new);
			}
		}
		$details = $before->details;
		unset($details['segments']);
		$changes = [...$changes, ...self::difference('', $details, $this->details), ...$this->legChanges()];

		foreach ($changes as $change) {
			if (!self::isTimezone($change->path)) {
				return $changes;
			}
		}
		// A timezone is never shown by itself, so by itself it is nothing to ask.
		return [];
	}

	private static function isTimezone(string $path): bool {
		return str_ends_with(strtolower($path), 'timezone');
	}

	/**
	 * @return list<UpdateChange>
	 */
	private function legChanges(): array {
		$original = $this->before->details['segments'] ?? [];
		$original = is_array($original) ? array_values($original) : [];
		$changes = [];
		$added = [];
		$reorder = $this->blocks !== [];
		/** @var array<int, list<mixed>> $arrived */
		$arrived = [];
		foreach ($this->legs as ['leg' => $leg, 'from' => $from, 'block' => $block]) {
			if ($from !== null) {
				foreach (self::difference('segments.' . (string)$from, $original[$from] ?? null, $leg) as $change) {
					$changes[] = $change;
					$reorder = $reorder || str_ends_with($change->path, '.departureLocal');
				}
			} elseif ($block !== null) {
				$arrived[$block][] = $leg;
			} else {
				$reorder = true;
				$added[] = new UpdateChange(UpdateChange::ADD_LEG, 'segments.' . (string)(count($original) + count($added)), null, $leg);
			}
		}
		foreach ($this->blocks as $i => ['first' => $first, 'last' => $last]) {
			$changes[] = new UpdateChange(
				UpdateChange::REPLACE_LEGS,
				'segments.' . (string)$first . '-' . (string)$last,
				array_slice($original, $first, $last - $first + 1),
				$arrived[$i] ?? [],
			);
		}
		$changes = [...$changes, ...$added];
		$order = $reorder ? $this->departureOrder() : null;
		if ($order !== null) {
			$changes[] = new UpdateChange(UpdateChange::ORDER_LEGS, 'segments', null, $order);
		}
		return $changes;
	}

	/**
	 * The legs' positions in departure order, or null when that is how they are. A
	 * leg without a departure stays behind the one before it.
	 *
	 * @return list<int>|null
	 */
	private function departureOrder(): ?array {
		// The order LegLayout has them in: added legs last.
		$legs = [];
		$added = [];
		foreach ($this->legs as $slot) {
			if ($slot['from'] === null && $slot['block'] === null) {
				$added[] = $slot['leg'];
			} else {
				$legs[] = $slot['leg'];
			}
		}
		$times = [];
		$last = '';
		foreach ([...$legs, ...$added] as $leg) {
			$last = (is_array($leg) ? self::text($leg['departureLocal'] ?? null) : null) ?? $last;
			$times[] = $last;
		}
		$order = array_keys($times);
		usort($order, static fn (int $a, int $b): int => [$times[$a], $a] <=> [$times[$b], $b]);
		return $order === array_keys($times) ? null : $order;
	}

	/**
	 * @return list<UpdateChange>
	 */
	private static function difference(string $path, mixed $old, mixed $new): array {
		if (LegLayout::same($old, $new)) {
			return [];
		}
		$key = substr((string)strrchr('.' . $path, '.'), 1);
		$isList = in_array($key, ['seats', 'passengers', 'guests'], true);
		$isMap = !$isList && is_array($new) && $new !== [] && !array_is_list($new);
		// What is new in a list is one thing, not a field at a time.
		$isNew = $old === null && ctype_digit($key);
		if (is_array($new) && ($isList || $isMap) && !$isNew && ($old === null || is_array($old))) {
			$changes = [];
			foreach (array_keys($new + ($old ?? [])) as $child) {
				$changes = [...$changes, ...self::difference(
					($path === '' ? '' : $path . '.') . (string)$child,
					$old[$child] ?? null,
					$new[$child] ?? null,
				)];
			}
			return $changes;
		}
		$kind = match (true) {
			preg_match('/^(?:passengers|guests)\.\d+$/', $path) === 1 => UpdateChange::ADD_PASSENGER,
			preg_match('/^segments\.\d+\.cancelled$/', $path) === 1 => UpdateChange::CANCEL_LEG,
			default => UpdateChange::FIELD,
		};
		return [new UpdateChange($kind, $path, $old, $new)];
	}

	/** A value as text, or null for anything that is not one, blank included. */
	public static function text(mixed $value): ?string {
		if (is_int($value)) {
			return (string)$value;
		}
		$text = is_string($value) ? trim($value) : '';
		return $text === '' ? null : $text;
	}
}
