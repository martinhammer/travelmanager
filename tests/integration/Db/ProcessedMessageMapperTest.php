<?php

declare(strict_types=1);

namespace Integration\Db;

use OCA\TravelManager\Db\ProcessedMessage;
use OCA\TravelManager\Service\ListQuery;

// Tests have no autoloader, and PHPUnit loads files in alphabetical order.
require_once __DIR__ . '/MapperTestCase.php';

final class ProcessedMessageMapperTest extends MapperTestCase {
	/**
	 * Ids of one page, having checked that the total agrees with the filter.
	 *
	 * @return list<int>
	 */
	private function listed(mixed ...$parameters): array {
		$query = ListQuery::messages(...$parameters);
		$ids = self::ids($this->messages->findPage(self::USER, $query));
		self::assertSame(count($ids), $this->messages->countMatching(self::USER, $query->filter));
		return $ids;
	}

	public function testReceivedIsNewestFirstWithUndatedLastBothWays(): void {
		$undated = $this->message(['processedAt' => '2026-05-01 00:00:00']);
		$undatedLater = $this->message(['processedAt' => '2026-06-01 00:00:00']);
		$old = $this->message(['sentAt' => '2026-01-01 08:00:00']);
		$new = $this->message(['sentAt' => '2026-02-01 08:00:00']);

		self::assertSame([$new, $old, $undatedLater, $undated], $this->listed());
		self::assertSame([$old, $new, $undated, $undatedLater], $this->listed(sort: 'received', direction: 'asc'));
	}

	public function testSortsByProcessingAndAttempts(): void {
		$never = $this->message(['attempts' => 2]);
		$early = $this->message(['attempts' => 10, 'processedAt' => '2026-01-01 00:00:00']);
		$late = $this->message(['attempts' => 1, 'processedAt' => '2026-02-01 00:00:00']);

		self::assertSame([$late, $early, $never], $this->listed(sort: 'processed'));
		self::assertSame([$early, $late, $never], $this->listed(sort: 'processed', direction: 'asc'));
		self::assertSame([$early, $never, $late], $this->listed(sort: 'attempts'));
	}

	public function testSortsTextWithoutCaseAndBlanksLastBothWays(): void {
		$b = $this->message(['subject' => 'booking', 'sender' => 'klm']);
		$none = $this->message();
		$a = $this->message(['subject' => 'Amsterdam', 'sender' => 'Avis']);

		foreach (['subject', 'sender'] as $sort) {
			self::assertSame([$a, $b, $none], $this->listed(sort: $sort));
			self::assertSame([$b, $a, $none], $this->listed(sort: $sort, direction: 'desc'));
		}
	}

	public function testStatusSortsByWhatNeedsTheUserFirst(): void {
		$ids = [];
		foreach (array_reverse(ProcessedMessage::STATUS_ORDER) as $status) {
			$ids[] = $this->message(['status' => $status]);
		}
		self::assertSame(array_reverse($ids), $this->listed(sort: 'status'));
		self::assertSame($ids, $this->listed(sort: 'status', direction: 'desc'));
	}

	public function testFilters(): void {
		$at = static fn (int $day): array => ['sentAt' => '2026-01-0' . (string)$day . ' 00:00:00'];
		$failed = $this->message(['status' => 'failed'] + $at(1));
		$dropped = $this->message(['status' => 'dropped'] + $at(2));
		$settled = $this->message(['status' => 'failed', 'discarded' => true] + $at(3));
		$queued = $this->message(['status' => 'queued'] + $at(4));
		$sent = $this->message(['status' => 'processing'] + $at(5));
		$empty = $this->message(['status' => 'no_booking'] + $at(6));
		$unmatched = $this->message(['status' => 'unmatched'] + $at(7));

		self::assertSame([$unmatched, $empty, $sent, $queued, $settled, $dropped, $failed], $this->listed());
		self::assertSame([$dropped, $failed], $this->listed(filter: 'attention'));
		self::assertSame([$sent, $queued], $this->listed(filter: 'waiting'));
		self::assertSame([$unmatched, $settled], $this->listed(filter: 'discarded'));
		self::assertSame([$empty], $this->listed(filter: 'no_booking'));
		self::assertSame([], $this->listed(filter: 'bookings'));
	}

	public function testEveryMessageIsInExactlyOneFilter(): void {
		foreach (ProcessedMessage::STATUS_ORDER as $status) {
			$this->message(['status' => $status]);
			$this->message(['status' => $status, 'discarded' => true]);
		}
		$shared = [];
		foreach (array_diff(ListQuery::MESSAGE_FILTERS, ['all']) as $filter) {
			$shared = [...$shared, ...$this->listed(filter: $filter)];
		}
		$all = $this->listed();
		sort($shared);
		sort($all);
		self::assertSame($all, $shared);
	}

	public function testPagesCoverEveryRowOnceEvenWhenAllCompareEqual(): void {
		$expected = [];
		for ($i = 0; $i < 23; $i++) {
			$expected[] = $this->message(['sentAt' => '2026-01-01 00:00:00']);
		}
		foreach (ListQuery::MESSAGE_SORTS as $sort) {
			$seen = [];
			for ($offset = 0; $offset < 23; $offset += 5) {
				$query = ListQuery::messages(sort: $sort, offset: $offset, limit: 5);
				$seen = [...$seen, ...self::ids($this->messages->findPage(self::USER, $query))];
			}
			self::assertSame($expected, $seen, $sort);
		}
		self::assertSame(23, $this->messages->countMatching(self::USER, 'all'));
	}

	public function testAListRowSaysWhetherThereIsTextWithoutCarryingIt(): void {
		$this->message(['messageId' => '<full@example.com>', 'bodyText' => 'Dear guest', 'lastResponse' => '{}']);
		$this->message(['messageId' => '<bare@example.com>']);
		$this->message(['messageId' => '<blank@example.com>', 'bodyText' => '']);

		$full = $this->messages->findSummaryByMessageId(self::USER, '<full@example.com>')?->jsonSerialize();
		self::assertNotNull($full);
		self::assertArrayNotHasKey('lastResponse', $full);
		self::assertArrayNotHasKey('bodyText', $full);
		self::assertSame([true, true], [$full['canRetry'], $full['hasResponse']]);

		foreach (['<bare@example.com>', '<blank@example.com>'] as $id) {
			$row = $this->messages->findSummaryByMessageId(self::USER, $id)?->jsonSerialize();
			self::assertSame([false, false], [$row['canRetry'] ?? null, $row['hasResponse'] ?? null]);
		}
	}

	public function testFindsWhichMessageIdsAreKnown(): void {
		$this->message(['messageId' => '<a@example.com>']);
		$this->message(['messageId' => '12345']);
		$this->message(['messageId' => '<theirs@example.com>'], self::OTHER);
		// More than one slice of the IN list, with a known one in each.
		$asked = ['<a@example.com>', '<A@example.com>', '<theirs@example.com>'];
		for ($i = 0; $i < 600; $i++) {
			$asked[] = '<new-' . (string)$i . '@example.com>';
		}
		$asked[] = '12345';

		$known = $this->messages->findKnownMessageIds(self::USER, $asked);
		sort($known);
		self::assertSame(['12345', '<a@example.com>'], $known);
		self::assertSame([], $this->messages->findKnownMessageIds(self::USER, []));
	}

	public function testNothingOfAnotherUserIsReachable(): void {
		$this->message(['messageId' => '<theirs@example.com>', 'status' => 'failed'], self::OTHER);

		foreach (ListQuery::MESSAGE_FILTERS as $filter) {
			self::assertSame([], $this->listed(filter: $filter));
		}
		self::assertNull($this->messages->findSummaryByMessageId(self::USER, '<theirs@example.com>'));
	}
}
