<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\ExtractionService;
use OCA\TravelManager\Service\YearGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** When a year is the model's own, and what it should have been. Pure. */
final class YearGuardTest extends TestCase {
	/**
	 * @return array<string, array{string, ?string, list<string>, list<string>}>
	 */
	public static function dates(): array {
		$outlook = "From: SAS <a@example.com>\nSent: 24 May 2026 16:45\nTo: b@example.com\n25 May 16:00";
		return [
			// text, received on, the model's dates, what they become
			'forwarded much later' => [$outlook, '2026-12-31', ['2023-05-25'], ['2026-05-25']],
			'forwarded from Gmail' => ["From: SAS <a@example.com>\nDate: Sun, May 24, 2026 at 4:45 PM\n25 May", '2026-12-31', ['2023-05-25'], ['2026-05-25']],
			'received directly' => ['25 May', '2026-05-24', ['2025-05-25'], ['2026-05-25']],
			'next year' => ['3 January', '2026-12-20', ['2024-01-03'], ['2027-01-03']],
			'over New Year' => ['30 Dec - 2 Jan', '2026-12-20', ['2023-12-30', '2024-01-02'], ['2026-12-30', '2027-01-02']],
			'a delay reported the day after' => ['24 May', '2026-05-25', ['2023-05-24'], ['2026-05-24']],
			'an invoice after the stay' => ['3 May', '2026-06-10', ['2026-05-03'], ['2026-05-03']],
			'already right' => ['25 May', '2026-05-24', ['2026-05-25'], ['2026-05-25']],
			'the email says so' => ['25 May 2023', '2026-05-24', ['2023-05-25'], ['2023-05-25']],
			'with two digits' => ['25MAY23', '2026-05-24', ['2023-05-25'], ['2023-05-25']],
			'with two digits and dots' => ['25.05.23', '2026-05-24', ['2023-05-25'], ['2023-05-25']],
			'a year only within a link' => ['25 May <https://example.com/2023/x>', '2026-05-24', ['2023-05-25'], ['2026-05-25']],
			'not known when it was sent' => ['25 May', null, ['2023-05-25'], ['2023-05-25']],
			'a day the right year lacks' => ['29 February', '2026-02-01', ['2024-02-29'], ['2024-02-29']],
			'a departure date is no sent date' => ["Date: 25 May 2024\nFrom: Oslo", '2026-05-24', ['2023-05-25'], ['2026-05-25']],
			'a ticket that only dates itself' => ["From: a@example.com <a@example.com>\nSent: 24 September 2025 10:37\nDate of Issue:    24SEP25\nSK 4745  /  25MAY Oslo\n(EC) No. 2027/97", '2026-12-31', ['2025-05-25'], ['2026-05-25']],
			'issued the American way' => ['Issued September 24, 2025 (09/24/2025, 2025-09-24, 24.09.25). 25 May', '2025-09-24', ['2025-05-25'], ['2026-05-25']],
			'another date has the year' => ['Sent 24 September 2025. Your stay of 25 May 2025', '2025-09-24', ['2025-05-25'], ['2025-05-25']],
			'not a date' => ['25 May', '2026-05-24', ['tomorrow'], ['tomorrow']],
		];
	}

	/**
	 * @param list<string> $given
	 * @param list<string> $expected
	 */
	#[DataProvider('dates')]
	public function testYears(string $text, ?string $receivedOn, array $given, array $expected): void {
		$legs = static fn (array $dates): array => ['segments' => array_map(static fn (string $d): array => ['departureLocal' => $d], $dates)];

		[$details, $note] = (new YearGuard($text, $receivedOn))->correct($legs($given), (new ExtractionService())->normalizeDate(...));

		self::assertSame($expected, array_map(static fn (array $leg): string => substr($leg['departureLocal'], 0, 10), $details['segments']));
		self::assertSame($given !== $expected, $note !== null);
	}
}
