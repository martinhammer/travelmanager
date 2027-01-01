<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * Puts right a year the model made up. **Pure.**
 *
 * Many emails say "25 May" and no year, and the schema asks for a full date, so
 * the model fills one in: observed, 2023 for an email sent in May 2026. The prompt
 * asks for the year that follows from the sent date; this catches what does not.
 *
 * Only a year that is nowhere in the email, other than in the day it was sent, is
 * touched, and only when the date is
 * nowhere near the email either: what the email says stands, however odd.
 */
final class YearGuard {
	private const DATE_KEYS = ['departureLocal', 'arrivalLocal', 'local'];
	/** A receipt or an invoice may come this long after the journey. */
	private const DAYS_BEFORE = 90;
	private const DAYS_AFTER = 366;
	/** What a corrected date may lie before the email: a delay reported the day after. */
	private const GRACE_DAYS = 7;

	private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
		'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

	private string $text;
	private ?\DateTimeImmutable $sent;

	/**
	 * @param string|null $receivedOn when the email came in, `Y-m-d`
	 */
	public function __construct(string $emailText, ?string $receivedOn) {
		// The addresses behind links are full of digits nobody reads as a year.
		$this->text = preg_replace('~https?://\S+~i', ' ', mb_scrub($emailText, 'UTF-8')) ?? $emailText;
		$this->sent = $this->forwardedOn() ?? self::date($receivedOn);
		if ($this->sent !== null) {
			$this->text = self::without($this->sent, $this->text);
		}
	}

	/**
	 * The text without the day it was sent, which says nothing about the journey.
	 * Observed: a ticket issued 24SEP25 for "25MAY" was read as May 2025.
	 */
	private static function without(\DateTimeImmutable $day, string $text): string {
		$d = '0?' . $day->format('j');
		$m = '0?' . $day->format('n');
		$y = '(?:' . $day->format('Y') . '|' . $day->format('y') . ')';
		$name = $day->format('M') . '[a-z]*';
		return preg_replace([
			'/(?<!\d)' . $d . '(?:st|nd|rd|th)?[\s.,\-]*' . $name . '[\s.,\-]*' . $y . '(?!\d)/i',
			'/\b' . $name . '[\s.,\-]*' . $d . '(?:st|nd|rd|th)?[\s.,\-]+' . $y . '(?!\d)/i',
			'/(?<!\d)(?:' . $d . '([.\/\-])' . $m . '|' . $m . '([.\/\-])' . $d . ')[.\/\-]' . $y . '(?!\d)/',
			'/(?<!\d)' . $day->format('Y') . '([.\/\-])' . $m . '[.\/\-]' . $d . '(?!\d)/',
		], ' ', $text) ?? $text;
	}

	/**
	 * @param array<array-key, mixed> $details one booking's, with its dates normalised by $normalize
	 * @param \Closure(mixed): ?string $normalize
	 * @return array{0: array<array-key, mixed>, 1: ?string} the details, and what was changed or null
	 */
	public function correct(array $details, \Closure $normalize): array {
		if ($this->sent === null) {
			return [$details, null];
		}
		$guessed = [];
		array_walk_recursive($details, function (mixed $value, int|string $key) use (&$guessed, $normalize): void {
			$date = in_array($key, self::DATE_KEYS, true) ? $normalize($value) : null;
			if ($date !== null && !$this->isInText(substr($date, 0, 4))) {
				$guessed[] = $date;
			}
		});
		/** @var list<string> $guessed */
		if ($guessed === []) {
			return [$details, null];
		}
		$first = self::date(min($guessed));
		if ($first === null || $this->isNearEmail($first)) {
			return [$details, null];
		}
		$from = (int)$first->format('Y');
		$shift = $this->yearFor($first) - $from;

		// All by as many years, so that a journey over New Year stays one.
		$isMoved = false;
		array_walk_recursive($details, function (mixed &$value, int|string $key) use ($normalize, $shift, &$isMoved): void {
			$date = in_array($key, self::DATE_KEYS, true) ? $normalize($value) : null;
			if ($date === null || $this->isInText(substr($date, 0, 4))) {
				return;
			}
			$moved = sprintf('%04d', (int)substr($date, 0, 4) + $shift) . substr($date, 4);
			// 29 February does not exist in every year.
			if (self::date($moved) !== null) {
				$value = $moved;
				$isMoved = true;
			}
		});
		if (!$isMoved) {
			return [$details, null];
		}
		return [$details, 'the email gives no year for its dates and the model answered ' . $from . '; read as ' . ($from + $shift)
			. ', the first after the email was sent (' . $this->sent->format('Y-m-d') . ')'];
	}

	private function isNearEmail(\DateTimeImmutable $date): bool {
		return $this->sent !== null
			&& $date >= $this->sent->modify('-' . self::DAYS_BEFORE . ' days')
			&& $date <= $this->sent->modify('+' . self::DAYS_AFTER . ' days');
	}

	/** The year that makes this day the first one after the email. */
	private function yearFor(\DateTimeImmutable $date): int {
		if ($this->sent === null) {
			return (int)$date->format('Y');
		}
		$earliest = $this->sent->modify('-' . self::GRACE_DAYS . ' days');
		$year = (int)$earliest->format('Y');
		return $date->format('m-d') < $earliest->format('m-d') ? $year + 1 : $year;
	}

	/** Whether the email has the year, as 2026 or as the end of a date: 25MAY26, 25.05.26. */
	private function isInText(string $year): bool {
		$short = substr($year, 2);
		return preg_match('/(?<!\d)(?:\d{4})?' . $year . '(?:\d{4})?(?!\d)/', $this->text) === 1
			|| preg_match('/(?:\d[\/.\-]\d{1,2}[\/.\-]|\d[\s.\-]*\p{L}{3,9}[\s.\-\']*)' . $short . '(?![\d:])/u', $this->text) === 1;
	}

	/**
	 * When a forwarded email was first sent, from the header the mail client put in
	 * the text. The last one, as that is the oldest of a chain. Read in English and
	 * in ISO form only; anything else leaves the date it was received.
	 */
	private function forwardedOn(): ?\DateTimeImmutable {
		preg_match_all('/^[>\s*]*From:.*\R(?:[>\s*]*\R)?[>\s*]*(?:Sent|Date):(.*)$/mi', $this->text, $matches, PREG_SET_ORDER);
		$last = array_pop($matches);
		if ($last === null) {
			return null;
		}
		$line = $last[1] ?? '';
		$parts = match (true) {
			preg_match('/(\d{4})-(\d{2})-(\d{2})/', $line, $m) === 1 => [$m[1], $m[2], $m[3]],
			preg_match('/\b(\d{1,2})\.? ([a-z]{3})[a-z]*\.?,? (\d{4})/i', $line, $m) === 1 => [$m[3], self::MONTHS[strtolower($m[2])] ?? 0, $m[1]],
			preg_match('/\b([a-z]{3})[a-z]*\.? (\d{1,2}),? (\d{4})/i', $line, $m) === 1 => [$m[3], self::MONTHS[strtolower($m[1])] ?? 0, $m[2]],
			default => null,
		};
		return $parts === null ? null : self::date(sprintf('%04d-%02d-%02d', (int)$parts[0], (int)$parts[1], (int)$parts[2]));
	}

	private static function date(?string $value): ?\DateTimeImmutable {
		if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}
		return new \DateTimeImmutable($m[0] . 'T00:00:00Z');
	}
}
