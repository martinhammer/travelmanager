<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * When a forwarded email was first sent, from the header the mail program copies
 * into the text. **Pure.**
 *
 * A mailbox of its own is mostly filled by forwarding, days or months later and in
 * any order, while which of two emails is the later decides what an update may
 * change, and a date without a year is read by the day of the email.
 *
 * English labels only, with English or ISO dates. The header names no time zone, so
 * the time is taken as it stands.
 */
final class ForwardedMail {
	/** English, the Nordic languages, German, French, Spanish and Dutch. */
	private const SUBJECT_PREFIX = '/^\s*(?:fwd?|vs|vb|vl|wg|tr|rv|doorst)\s*:/i';
	private const LABEL = '/^[>\s*_]*(From|Sent|Date|Subject):[*_]*\s*(.*)$/i';
	/** How far below From: the other lines may be, blank ones aside. */
	private const HEADER_LINES = 7;

	private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
		'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

	/**
	 * When the email was written: the original's date for a forwarded one, otherwise
	 * the date it arrived with.
	 */
	public static function sentAt(?\DateTimeInterface $arrived, ?string $subject, string $text): ?\DateTimeImmutable {
		$original = self::originalDate($subject, $text);
		if ($arrived === null) {
			return $original;
		}
		$arrived = \DateTimeImmutable::createFromInterface($arrived);
		// Nothing is forwarded before it is sent; a day allows for the time zone.
		return $original !== null && $original <= $arrived->modify('+1 day') ? $original : $arrived;
	}

	private static function originalDate(?string $subject, string $text): ?\DateTimeImmutable {
		$lines = preg_split('/\R/', mb_scrub($text, 'UTF-8'));
		if ($lines === false) {
			return null;
		}
		$isForwarded = preg_match(self::SUBJECT_PREFIX, $subject ?? '') === 1;
		$date = null;
		foreach (self::headers($lines) as $header) {
			// Without a word above the header it is a forward whatever the subject. A
			// reply has its answer there, and that is as new as the email itself.
			if (!$isForwarded && ($date !== null || self::saysSomething(array_slice($lines, 0, $header['line'])))) {
				break;
			}
			$date = self::read($header['date']);
			if ($date === null) {
				return null;
			}
			// Forwarded twice: the next header is the original's. Otherwise that
			// next one is what the original email was itself an answer to.
			$isForwarded = preg_match(self::SUBJECT_PREFIX, $header['subject']) === 1;
			if (!$isForwarded) {
				break;
			}
		}
		return $date;
	}

	/**
	 * @param list<string> $lines
	 * @return list<array{line: int, date: string, subject: string}>
	 */
	private static function headers(array $lines): array {
		$headers = [];
		foreach ($lines as $start => $line) {
			if (preg_match(self::LABEL, $line, $m) !== 1 || strcasecmp($m[1], 'From') !== 0) {
				continue;
			}
			$date = null;
			$subject = null;
			$seen = 0;
			for ($i = $start + 1; $seen < self::HEADER_LINES && isset($lines[$i]); $i++) {
				if (trim($lines[$i]) === '') {
					continue;
				}
				$seen++;
				if (preg_match(self::LABEL, $lines[$i], $m) !== 1) {
					continue;
				}
				$label = strtolower($m[1]);
				if ($label === 'from') {
					break;
				}
				if ($label === 'subject') {
					$subject ??= $m[2];
				} else {
					$date ??= $m[2];
				}
			}
			// A timetable has a From: and a Date: as well, but no subject.
			if ($date !== null && $subject !== null) {
				$headers[] = ['line' => $start, 'date' => $date, 'subject' => $subject];
			}
		}
		return $headers;
	}

	/**
	 * @param list<string> $lines
	 */
	private static function saysSomething(array $lines): bool {
		foreach ($lines as $line) {
			if (preg_match('/[\p{L}\p{N}]/u', $line) === 1 && preg_match('/forwarded message/i', $line) !== 1) {
				return true;
			}
		}
		return false;
	}

	private static function read(string $value): ?\DateTimeImmutable {
		[$year, $month, $day] = match (true) {
			preg_match('/(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1 => [(int)$m[1], (int)$m[2], (int)$m[3]],
			preg_match('/\b(\d{1,2})\.? ([a-z]{3})[a-z]*\.?,? (\d{4})/i', $value, $m) === 1 => [(int)$m[3], self::MONTHS[strtolower($m[2])] ?? 0, (int)$m[1]],
			preg_match('/\b([a-z]{3})[a-z]*\.? (\d{1,2}),? (\d{4})/i', $value, $m) === 1 => [(int)$m[3], self::MONTHS[strtolower($m[1])] ?? 0, (int)$m[2]],
			default => [0, 0, 0],
		};
		if (!checkdate($month, $day, $year)) {
			return null;
		}
		$hour = 0;
		$minute = 0;
		if (preg_match('/\b(\d{1,2}):(\d{2})(?::\d{2})?(?:\s*([ap])\.?m)?/iu', $value, $m) === 1) {
			$hour = (int)$m[1];
			$minute = (int)$m[2];
			if (isset($m[3])) {
				$hour = $hour % 12 + (strtolower($m[3]) === 'p' ? 12 : 0);
			}
		}
		return new \DateTimeImmutable(sprintf('%04d-%02d-%02dT%02d:%02d:00Z', $year, $month, $day, min($hour, 23), min($minute, 59)));
	}
}
