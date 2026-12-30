<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Service\Dto\UpdateChange;

/**
 * Where a change set moves a booking's legs, forwards and back. Pure.
 *
 * Three moves, in this order: blocks are replaced in place, added legs go at the
 * end, and the whole is put in departure order.
 *
 * @psalm-suppress MixedAssignment the details are loose JSON, checked where they are used
 */
final class LegLayout {
	/** @var list<array{first: int, last: int, before: list<mixed>, after: list<mixed>}> in leg order */
	private array $blocks = [];

	/** @var list<mixed> */
	private array $added = [];

	/** How many legs there were, known only when some were added. */
	private ?int $count = null;

	/** @var list<int>|null for each final position, the one before ordering */
	private ?array $order = null;

	/**
	 * @param list<UpdateChange> $changes
	 * @return self|null null when the changes are not ones the planner could have made
	 */
	public static function of(array $changes): ?self {
		$layout = new self();
		foreach ($changes as $change) {
			switch ($change->kind) {
				case UpdateChange::REPLACE_LEGS:
					$range = self::range($change->path);
					$before = self::list($change->before);
					$after = self::list($change->after);
					if ($range === null || $before === null || $after === null || count($before) !== $range[1] - $range[0] + 1) {
						return null;
					}
					$layout->blocks[] = ['first' => $range[0], 'last' => $range[1], 'before' => $before, 'after' => $after];
					break;
				case UpdateChange::ADD_LEG:
					$index = self::index($change->path);
					if ($index === null || $index !== ($layout->count ?? $index) + count($layout->added)) {
						return null;
					}
					$layout->count ??= $index;
					$layout->added[] = $change->after;
					break;
				case UpdateChange::ORDER_LEGS:
					$order = [];
					foreach (self::list($change->after) ?? [null] as $position) {
						if (!is_int($position)) {
							return null;
						}
						$order[] = $position;
					}
					$sorted = $order;
					sort($sorted);
					if ($sorted !== array_keys($order)) {
						return null;
					}
					$layout->order = $order;
					break;
			}
		}
		usort($layout->blocks, static fn (array $a, array $b): int => $a['first'] <=> $b['first']);
		$free = 0;
		foreach ($layout->blocks as $block) {
			if ($block['first'] < $free) {
				return null;
			}
			$free = $block['last'] + 1;
		}
		return $layout;
	}

	/**
	 * @param list<mixed> $legs
	 * @return list<mixed>
	 */
	public function apply(array $legs): array {
		foreach (array_reverse($this->blocks) as $block) {
			array_splice($legs, $block['first'], $block['last'] - $block['first'] + 1, $block['after']);
		}
		$legs = [...$legs, ...$this->added];
		if ($this->order === null || count($this->order) !== count($legs)) {
			return $legs;
		}
		return array_map(static fn (int $position): mixed => $legs[$position], $this->order);
	}

	/**
	 * @param list<mixed> $legs
	 * @return list<mixed>|null null when these are not the legs apply() left
	 */
	public function revert(array $legs): ?array {
		if ($this->order !== null) {
			if (count($this->order) !== count($legs)) {
				return null;
			}
			$placed = [];
			foreach ($this->order as $i => $position) {
				$placed[$position] = $legs[$i];
			}
			ksort($placed);
			$legs = array_values($placed);
		}
		if ($this->added !== []) {
			$tail = array_splice($legs, max(0, count($legs) - count($this->added)));
			if (!self::same($tail, $this->added)) {
				return null;
			}
		}
		foreach (array_reverse($this->blocks) as $block) {
			$shift = 0;
			foreach ($this->blocks as $earlier) {
				if ($earlier['first'] < $block['first']) {
					$shift += self::growth($earlier);
				}
			}
			$taken = array_splice($legs, $block['first'] + $shift, count($block['after']), $block['before']);
			if (!self::same($taken, $block['after'])) {
				return null;
			}
		}
		return $this->count === null || $this->count === count($legs) ? $legs : null;
	}

	/** Where a leg was before the changes, or null for one they brought in. */
	public function before(int $index): ?int {
		$index = $this->order[$index] ?? $index;
		$shift = 0;
		foreach ($this->blocks as $block) {
			if ($index < $block['first'] + $shift) {
				break;
			}
			if ($index < $block['first'] + $shift + count($block['after'])) {
				return null;
			}
			$shift += self::growth($block);
		}
		$index -= $shift;
		return $this->count !== null && $index >= $this->count ? null : $index;
	}

	/** Whether the booking gained or lost legs, or had some swapped. */
	public function changesLegs(): bool {
		return $this->blocks !== [] || $this->added !== [];
	}

	/**
	 * Whether two stored values say the same. A field that is null, empty or not
	 * there is one and the same: undo restores a missing field as not there, and an
	 * earlier update must still recognise its legs after that.
	 */
	public static function same(mixed $a, mixed $b): bool {
		$flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
		return $a === $b || json_encode(self::said($a), $flags) === json_encode(self::said($b), $flags);
	}

	private static function said(mixed $value): mixed {
		if (!is_array($value)) {
			return $value;
		}
		if (array_is_list($value)) {
			return $value === [] ? null : array_map(self::said(...), $value);
		}
		$value = array_filter(array_map(self::said(...), $value), static fn (mixed $part): bool => $part !== null);
		ksort($value);
		return $value === [] ? null : $value;
	}

	/**
	 * @param array{first: int, last: int, before: list<mixed>, after: list<mixed>} $block
	 */
	private static function growth(array $block): int {
		return count($block['after']) - count($block['before']);
	}

	/**
	 * @return array{0: int, 1: int}|null
	 */
	private static function range(string $path): ?array {
		return preg_match('/^segments\.(\d{1,6})-(\d{1,6})$/D', $path, $m) === 1 && (int)$m[1] <= (int)$m[2]
			? [(int)$m[1], (int)$m[2]]
			: null;
	}

	private static function index(string $path): ?int {
		return preg_match('/^segments\.(\d{1,6})$/D', $path, $m) === 1 ? (int)$m[1] : null;
	}

	/**
	 * @return list<mixed>|null
	 */
	private static function list(mixed $value): ?array {
		return is_array($value) && array_is_list($value) ? $value : null;
	}
}
