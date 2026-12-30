<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * Finds which leg of an email is which leg of the booking. Pure.
 *
 * Every step takes only legs no earlier step took, and the nearest departure when
 * several fit. What is left of the email's legs is new to the booking.
 */
final class LegPairing {
	/** @var array<int, int> booking leg => email leg */
	public array $pairs = [];

	/** @var list<array{first: int, last: int, from: int, to: int}> booking legs first to last become email legs from to to */
	public array $blocks = [];

	/** @var list<int> email legs to add */
	public array $added = [];

	/** @var list<int> email legs that say too little, or are cancelled, and match nothing */
	public array $leftOver = [];

	/**
	 * @param list<array<array-key, mixed>|null> $current null for one that cannot be read
	 * @param list<array<array-key, mixed>> $incoming
	 * @param list<bool> $replaceable whether a reroute may take out that booking leg
	 */
	public function __construct(
		private array $current,
		private array $incoming,
		private array $replaceable,
	) {
		$this->step(fn (array $a, array $b): bool => $this->sameNumber($a, $b)
			&& self::places($a, $b, 'origin') !== false
			&& self::places($a, $b, 'destination') !== false);
		// Another service on the same day is this one renumbered, unless this one
		// was cancelled: then it is what runs instead, and must not end up cancelled.
		$this->step(fn (array $a, array $b): bool => self::sameDay($a, $b)
			&& !(self::isCancelled($a) && self::number($a) !== null && self::number($b) !== null && !$this->sameNumber($a, $b))
			&& self::places($a, $b, 'origin') === true
			&& self::places($a, $b, 'destination') === true);
		$this->reroutes();
		$this->step(fn (array $a, array $b): bool => $this->sameNumber($a, $b)
			&& (self::places($a, $b, 'origin') === true || self::sameDay($a, $b)));

		foreach ($this->incoming as $i => $leg) {
			if (!$this->isFreeIncoming($i)) {
				continue;
			}
			if ($this->canBeNew($leg)) {
				$this->added[] = $i;
			} else {
				$this->leftOver[] = $i;
			}
		}
	}

	/**
	 * @param \Closure(array<array-key, mixed>, array<array-key, mixed>): bool $fits
	 */
	private function step(\Closure $fits): void {
		$found = [];
		foreach ($this->current as $c => $leg) {
			foreach ($this->incoming as $i => $candidate) {
				if ($leg !== null && $this->isFreeCurrent($c) && $this->isFreeIncoming($i) && $fits($leg, $candidate)) {
					$found[] = [UpdateComparison::distance(self::text($leg, 'departureLocal'), self::text($candidate, 'departureLocal')), $c, $i];
				}
			}
		}
		sort($found);
		foreach ($found as [, $c, $i]) {
			if ($this->isFreeCurrent($c) && $this->isFreeIncoming($i)) {
				$this->pairs[$c] = $i;
			}
		}
	}

	/**
	 * Runs of legs that start and end at the same places as a run of the booking.
	 * Shortest first, so that an outward and a return that were both rerouted are
	 * two blocks rather than one from home to home.
	 */
	private function reroutes(): void {
		while (($block = $this->shortestReroute()) !== null) {
			$from = $this->incoming[$block['from']];
			$leg = $this->current[$block['first']];
			if ($block['first'] === $block['last'] && $block['from'] === $block['to'] && $leg !== null
				&& !self::isCancelled($leg)
				&& (self::number($from) === null || self::number($leg) === null)) {
				// One leg for one leg, and nothing says it is another service: the
				// same one on another day. Replacing it would drop what the email
				// left out. A cancelled one does not move, so that is replaced.
				$this->pairs[$block['first']] = $block['from'];
				continue;
			}
			$this->blocks[] = $block;
		}
	}

	/**
	 * @return array{first: int, last: int, from: int, to: int}|null
	 */
	private function shortestReroute(): ?array {
		$best = null;
		$bestRank = null;
		foreach ($this->runs(count($this->current), fn (int $c): bool => $this->isReplaceable($c), static fn (): bool => true) as [$first, $last]) {
			foreach ($this->runs(count($this->incoming), fn (int $i): bool => $this->isFreeIncoming($i) && $this->canBeNew($this->incoming[$i]), $this->connects(...)) as [$from, $to]) {
				$start = $this->current[$first] ?? [];
				if (self::places($start, $this->incoming[$from], 'origin') !== true
					|| self::places($this->current[$last] ?? [], $this->incoming[$to], 'destination') !== true) {
					continue;
				}
				$rank = [
					$last - $first + $to - $from,
					UpdateComparison::distance(self::text($start, 'departureLocal'), self::text($this->incoming[$from], 'departureLocal')),
				];
				if ($bestRank === null || $rank < $bestRank) {
					$bestRank = $rank;
					$best = ['first' => $first, 'last' => $last, 'from' => $from, 'to' => $to];
				}
			}
		}
		return $best;
	}

	/**
	 * Every run of neighbours that are all free.
	 *
	 * @param \Closure(int): bool $free
	 * @param \Closure(int, int): bool $joined whether a leg may follow the one before it
	 * @return list<array{0: int, 1: int}>
	 */
	private function runs(int $count, \Closure $free, \Closure $joined): array {
		$runs = [];
		for ($first = 0; $first < $count; $first++) {
			for ($last = $first; $last < $count && $free($last) && ($last === $first || $joined($last - 1, $last)); $last++) {
				$runs[] = [$first, $last];
			}
		}
		return $runs;
	}

	private function connects(int $i, int $next): bool {
		return UpdateComparison::samePlace(
			self::text($this->incoming[$i], 'destination'),
			self::text($this->incoming[$next], 'origin'),
		) === true;
	}

	private function isReplaceable(int $c): bool {
		return $this->current[$c] !== null && $this->replaceable[$c] && $this->isFreeCurrent($c);
	}

	private function isFreeCurrent(int $c): bool {
		if (isset($this->pairs[$c])) {
			return false;
		}
		foreach ($this->blocks as $block) {
			if ($c >= $block['first'] && $c <= $block['last']) {
				return false;
			}
		}
		return true;
	}

	private function isFreeIncoming(int $i): bool {
		if (in_array($i, $this->pairs, true)) {
			return false;
		}
		foreach ($this->blocks as $block) {
			if ($i >= $block['from'] && $i <= $block['to']) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A leg needs a date, and something to know it by: a date alone would be added
	 * again by every email that repeats it.
	 *
	 * @param array<array-key, mixed> $leg
	 */
	private function canBeNew(array $leg): bool {
		return UpdateComparison::day(self::text($leg, 'departureLocal')) !== null
			&& (self::number($leg) !== null || (self::text($leg, 'origin') !== null && self::text($leg, 'destination') !== null))
			&& !self::isCancelled($leg);
	}

	/**
	 * @param array<array-key, mixed> $leg
	 */
	private static function isCancelled(array $leg): bool {
		return ($leg['cancelled'] ?? null) === true;
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @param array<array-key, mixed> $b
	 */
	private function sameNumber(array $a, array $b): bool {
		return UpdateComparison::sameService(self::number($a), self::number($b));
	}

	/**
	 * @param array<array-key, mixed> $leg
	 */
	private static function number(array $leg): ?string {
		return self::text($leg, 'flightNumber') ?? self::text($leg, 'serviceNumber');
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @param array<array-key, mixed> $b
	 */
	private static function sameDay(array $a, array $b): bool {
		$day = UpdateComparison::day(self::text($a, 'departureLocal'));
		return $day !== null && $day === UpdateComparison::day(self::text($b, 'departureLocal'));
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @param array<array-key, mixed> $b
	 */
	private static function places(array $a, array $b, string $end): ?bool {
		return UpdateComparison::samePlace(self::text($a, $end), self::text($b, $end));
	}

	/**
	 * @param array<array-key, mixed> $leg
	 */
	private static function text(array $leg, string $key): ?string {
		return UpdateDraft::text($leg[$key] ?? null);
	}
}
