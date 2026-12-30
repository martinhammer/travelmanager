<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\Service\Dto\AppliedUpdate;
use OCA\TravelManager\Service\Dto\UpdateChange;

/**
 * When the email that last set each value of a booking was sent. Pure.
 *
 * Paths are the booking's as it stands now. Going back through the applied
 * updates, a leg may have been somewhere else, so its position is translated on
 * the way. Null means not known. All dates are `Y-m-d\TH:i:s`, which compare as
 * text.
 */
final class FieldAges {
	/** @var list<array{sentAt: string, changes: list<UpdateChange>, layout: LegLayout}> latest first */
	private array $steps = [];

	/**
	 * @param string|null $createdFrom when the email that created the booking was sent
	 * @param list<AppliedUpdate> $applied in the order they were applied
	 */
	public function __construct(
		private ?string $createdFrom,
		array $applied = [],
	) {
		foreach (array_reverse($applied) as $update) {
			$this->steps[] = [
				'sentAt' => $update->sentAt,
				'changes' => $update->changes,
				'layout' => LegLayout::of($update->changes) ?? new LegLayout(),
			];
		}
	}

	/** The age of one value. */
	public function of(string $path): ?string {
		foreach ($this->steps as $step) {
			$path = self::before($path, $step['layout']);
			if ($path === null) {
				return $step['sentAt'];
			}
			$setBy = self::setBy($path, $step['changes']);
			if ($setBy === null) {
				continue;
			}
			$movedFrom = self::movedFrom($path, $setBy, $step['changes']);
			if ($movedFrom === null) {
				return $step['sentAt'];
			}
			$path = $movedFrom;
		}
		return $this->createdFrom;
	}

	/** The newest age of anything in a leg. */
	public function ofLeg(int $index): ?string {
		$newest = null;
		$path = 'segments.' . (string)$index;
		foreach ($this->steps as $step) {
			$path = self::before($path, $step['layout']);
			if ($path === null) {
				return max($newest, $step['sentAt']);
			}
			foreach ($step['changes'] as $change) {
				if (str_starts_with($change->path, $path . '.')) {
					$newest = max($newest, $step['sentAt']);
				}
			}
		}
		return max($newest, $this->createdFrom);
	}

	/** The newest applied update that changed which legs there are. */
	public function ofLegSet(): ?string {
		$newest = null;
		foreach ($this->steps as $step) {
			if ($step['layout']->changesLegs()) {
				$newest = max($newest, $step['sentAt']);
			}
		}
		return $newest;
	}

	private static function before(string $path, LegLayout $layout): ?string {
		if (preg_match('/^segments\.(\d{1,6})(\..+)?$/D', $path, $m) !== 1) {
			return $path;
		}
		$index = $layout->before((int)$m[1]);
		return $index === null ? null : 'segments.' . (string)$index . ($m[2] ?? '');
	}

	/**
	 * @param list<UpdateChange> $changes
	 */
	private static function setBy(string $path, array $changes): ?UpdateChange {
		foreach ($changes as $change) {
			if ($change->kind === UpdateChange::ORDER_LEGS) {
				continue;
			}
			// Cancelling a leg settles everything about it, as cancelling the
			// booking does.
			$scope = $change->kind === UpdateChange::CANCEL_LEG
				? substr($change->path, 0, (int)strrpos($change->path, '.'))
				: $change->path;
			if ($path === $scope || str_starts_with($path, $scope . '.')) {
				return $change;
			}
		}
		return null;
	}

	/**
	 * A leg's only seat moves into the list when a second traveller gets one. That
	 * is no news about the seat, so its age is that of where it came from.
	 *
	 * @param list<UpdateChange> $changes
	 */
	private static function movedFrom(string $path, UpdateChange $setBy, array $changes): ?string {
		if (preg_match('/^(segments\.\d+)\.seats\.\d+\.(seat|coach)$/D', $path, $m) !== 1 || !is_array($setBy->after)) {
			return null;
		}
		$from = $m[1] . '.' . $m[2];
		foreach ($changes as $change) {
			if ($change->path === $from && $change->after === null
				&& $change->before !== null && $change->before === ($setBy->after[$m[2]] ?? null)) {
				return $from;
			}
		}
		return null;
	}
}
