<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * Whether two emails say the same thing in different words: places, people,
 * codes, times and plain text. Pure; see {@see UpdatePlanner}.
 */
final class UpdateComparison {
	/** Words that say what kind of place it is, not which. */
	private const PLACE_FILLER = ['airport', 'international', 'intl', 'station'];

	private const NAME_TITLES = ['mr', 'mrs', 'ms', 'miss', 'mstr', 'dr', 'adt', 'chd', 'inf'];
	/** Airlines also write a title onto the name: KARIMS. */
	private const GLUED_TITLES = '/^(?:mr|mrs|ms|miss|mstr|dr|adt|chd|inf)+$/';

	/** What a code may be introduced by: "Gate B12" is gate B12. */
	private const CODE_LABELS = [
		'terminal' => '/^(?:TERMINAL|T(?=\d))/',
		'gate' => '/^GATE/',
		'platform' => '/^(?:PLATFORM|TRACK)/',
		'coach' => '/^(?:COACH|CARRIAGE)/',
		'seat' => '/^SEAT/',
	];

	/* ----------------------------------------------------------------- places */

	/** Whether two places are one: true, false, or null when that cannot be told. */
	public static function samePlace(?string $a, ?string $b): ?bool {
		if ($a === null || $b === null) {
			return null;
		}
		$codeA = self::airportCode($a);
		$codeB = self::airportCode($b);
		if ($codeA !== null && $codeB !== null) {
			return $codeA === $codeB;
		}
		// "Brussels BRU" is "Zaventem (BRU)". Only as a yes: three capitals at the
		// end may as well be USA, or the ZOB every German coach station is called.
		if (($codeA !== null && $codeA === self::trailingCode($b)) || ($codeB !== null && $codeB === self::trailingCode($a))) {
			return true;
		}
		$wordsA = self::placeWords($a);
		$wordsB = self::placeWords($b);
		if ($wordsA === [] || $wordsB === []) {
			return null;
		}
		return array_diff($wordsA, $wordsB) === [] || array_diff($wordsB, $wordsA) === [];
	}

	private static function airportCode(string $place): ?string {
		return preg_match('/^\s*([A-Z]{3})\s*$|\(([A-Z]{3})\)/', $place, $m) === 1
			? ($m[2] ?? $m[1])
			: null;
	}

	private static function trailingCode(string $place): ?string {
		return preg_match('/\S\s+([A-Z]{3})\s*$/', $place, $m) === 1 ? $m[1] : null;
	}

	/**
	 * @return list<string> empty for a bare code, which says nothing about a name
	 */
	private static function placeWords(string $place): array {
		if (preg_match('/^\s*[A-Z]{3}\s*$/', $place) === 1) {
			return [];
		}
		$place = preg_replace(['/\([A-Z]{3}\)/', '/\bterminal(?:\s+\w{1,2}\b)?/iu'], ' ', $place) ?? $place;
		return array_values(array_diff(TextFold::words($place), self::PLACE_FILLER));
	}

	/* ----------------------------------------------------------------- people */

	/** One name, whatever its case, accents, word order and titles. */
	public static function sameName(string $a, string $b): bool {
		$left = self::nameWords($a);
		$right = self::nameWords($b);
		if ($left === [] || $right === []) {
			return false;
		}
		// Anne-Marie is ANNE MARIE on one ticket and ANNEMARIE on another.
		foreach ([$left, self::nameWords(str_replace('-', '', $a))] as $words) {
			foreach ([$right, self::nameWords(str_replace('-', '', $b))] as $others) {
				if (count($words) === count($others) && self::coveredBy($words, $others, false) !== null) {
					return true;
				}
			}
		}
		return self::sameNameWord(implode('', $left), implode('', $right));
	}

	/** One name with something left out or cut to an initial. */
	public static function nameContains(string $a, string $b): bool {
		if (self::sameName($a, $b)) {
			return true;
		}
		$left = self::nameWords($a);
		$right = self::nameWords($b);
		if (count($left) > count($right)) {
			[$left, $right] = [$right, $left];
		}
		// Initials alone say too little.
		return (self::coveredBy($left, $right, true) ?? 0) > 0;
	}

	/** How many names a name is made of, titles aside. */
	public static function nameLength(string $name): int {
		return count(self::nameWords($name));
	}

	/**
	 * @return list<string>
	 */
	private static function nameWords(string $name): array {
		return array_values(array_diff(TextFold::words($name), self::NAME_TITLES));
	}

	/**
	 * Whether every word finds a partner of its own on the other side.
	 *
	 * @param list<string> $words
	 * @param list<string> $others
	 * @return int|null how many were matched as whole words, or null when one has no partner
	 */
	private static function coveredBy(array $words, array $others, bool $initials): ?int {
		$whole = 0;
		$rest = [];
		foreach ($words as $word) {
			foreach ($others as $i => $other) {
				if (self::sameNameWord($word, $other)) {
					unset($others[$i]);
					$whole++;
					continue 2;
				}
			}
			$rest[] = $word;
		}
		// After the whole words, so that an initial does not take one's partner.
		foreach ($rest as $word) {
			foreach ($initials ? $others : [] as $i => $other) {
				if ((mb_strlen($word) === 1 || mb_strlen($other) === 1) && mb_substr($word, 0, 1) === mb_substr($other, 0, 1)) {
					unset($others[$i]);
					continue 2;
				}
			}
			return null;
		}
		return $whole;
	}

	private static function sameNameWord(string $a, string $b): bool {
		if ($a === $b) {
			return true;
		}
		[$short, $long] = strlen($a) < strlen($b) ? [$a, $b] : [$b, $a];
		return strlen($short) > 1
			&& str_starts_with($long, $short)
			&& preg_match(self::GLUED_TITLES, substr($long, strlen($short))) === 1;
	}

	/* ------------------------------------------------------------ codes, text */

	/** The digits of a ticket number, or the code it is when it has none. */
	public static function ticket(?string $value): ?string {
		$digits = preg_replace('/\D/', '', $value ?? '') ?? '';
		return $digits === '' ? TextFold::code($value) : $digits;
	}

	/**
	 * @param string $label what the code is of: a key of CODE_LABELS, or anything else
	 */
	public static function sameCode(?string $a, ?string $b, string $label = ''): bool {
		return self::bareCode($a, $label) === self::bareCode($b, $label);
	}

	private static function bareCode(?string $value, string $label): ?string {
		$code = TextFold::code($value);
		if ($code === null) {
			return null;
		}
		if (isset(self::CODE_LABELS[$label])) {
			$bare = preg_replace(self::CODE_LABELS[$label], '', $code) ?? '';
			$code = $bare === '' ? $code : $bare;
		}
		$short = ltrim($code, '0');
		return $short === '' ? $code : $short;
	}

	/** One service number, also when one side leaves out the carrier's prefix. */
	public static function sameService(?string $a, ?string $b): bool {
		[$prefixA, $numberA] = self::serviceParts($a);
		[$prefixB, $numberB] = self::serviceParts($b);
		return $numberA !== null && $numberA === $numberB
			&& ($prefixA === $prefixB || $prefixA === '' || $prefixB === '');
	}

	/**
	 * @return array{0: string, 1: ?string}
	 */
	private static function serviceParts(?string $value): array {
		$code = TextFold::code($value);
		if ($code === null) {
			return ['', null];
		}
		if (preg_match('/^([A-Z]{2,3}|[A-Z]\d|\d[A-Z]|)0*(\d+[A-Z]?)$/', $code, $m) === 1) {
			return [$m[1], $m[2]];
		}
		return ['', self::bareCode($code, '')];
	}

	/** Whether a text says nothing that the current one does not already say. */
	public static function saysNoMore(string $incoming, string $current): bool {
		return array_diff(self::textWords($incoming), self::textWords($current)) === [];
	}

	/**
	 * @return list<string> with "23kg" as two words, like "23 kg"
	 */
	private static function textWords(string $value): array {
		$spaced = preg_replace('/(?<=\d)(?=\p{L})|(?<=\p{L})(?=\d)/u', ' ', mb_scrub($value, 'UTF-8')) ?? $value;
		return TextFold::words($spaced);
	}

	/* ------------------------------------------------------------------ times */

	/**
	 * What an email's time makes of the current one.
	 *
	 * Midnight may be a bare date: the email then says the day and no more, and a
	 * stored one is a time not known yet.
	 *
	 * @return array{0: string, 1: bool}|null the new time and whether it only fills
	 *                                        in what was missing; null for no change
	 */
	public static function newTime(?string $current, string $incoming): ?array {
		$new = self::timeParts($incoming);
		if ($new === null) {
			return null;
		}
		[$day, $time] = $new;
		$old = $current === null ? null : self::timeParts($current);
		if ($old === null) {
			return [$day . 'T' . $time, $current === null];
		}
		[$oldDay, $oldTime] = $old;
		if ($day !== $oldDay) {
			return [$day . 'T' . ($time === '00:00:00' ? $oldTime : $time), false];
		}
		if ($time === '00:00:00' || $time === $oldTime) {
			return null;
		}
		return [$day . 'T' . $time, $oldTime === '00:00:00'];
	}

	/** The calendar day of a local time, or null. */
	public static function day(?string $value): ?string {
		return $value === null ? null : (self::timeParts($value)[0] ?? null);
	}

	/** Seconds between two local times; PHP_INT_MAX when either is not known. */
	public static function distance(?string $a, ?string $b): int {
		$from = $a === null ? null : self::timeParts($a);
		$to = $b === null ? null : self::timeParts($b);
		if ($from === null || $to === null) {
			return PHP_INT_MAX;
		}
		// Both read as UTC, which only serves to subtract them.
		$seconds = strtotime($from[0] . 'T' . $from[1] . 'Z') - strtotime($to[0] . 'T' . $to[1] . 'Z');
		return abs($seconds);
	}

	/**
	 * @return array{0: string, 1: string}|null day and time
	 */
	private static function timeParts(string $value): ?array {
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?)?/', trim($value), $m) !== 1
			|| !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}
		return [$m[1] . '-' . $m[2] . '-' . $m[3], ($m[4] ?? '00') . ':' . ($m[5] ?? '00') . ':' . ($m[6] ?? '00')];
	}
}
