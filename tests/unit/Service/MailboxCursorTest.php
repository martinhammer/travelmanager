<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Imap\MailboxStatus;
use OCA\TravelManager\Service\Dto\CursorState;
use OCA\TravelManager\Service\Dto\ReadPlan;
use OCA\TravelManager\Service\MailboxCursor;
use PHPUnit\Framework\TestCase;

/**
 * Where a read starts and how far the cursor moves. Pure — runs under the
 * standalone bootstrap. What matters throughout: the cursor never passes a UID
 * that is not settled, because nothing looks at it again.
 */
final class MailboxCursorTest extends TestCase {
	private MailboxCursor $cursor;

	protected function setUp(): void {
		parent::setUp();
		$this->cursor = new MailboxCursor();
	}

	/* ---------------------------------------------------------------- plan */

	public function testNoStoredStateStartsFromTheBeginning(): void {
		$plan = $this->cursor->plan(null, 'box', new MailboxStatus(7, 51));

		$this->assertSame(ReadPlan::START, $plan->action);
		$this->assertSame(ReadPlan::REASON_FIRST_READ, $plan->reason);
		$this->assertEquals(new CursorState('box', 7, 0), $plan->state);
	}

	public function testAnotherMailboxStartsOver(): void {
		$plan = $this->cursor->plan(new CursorState('old', 7, 50, 51, 2), 'box', new MailboxStatus(7, 51));

		$this->assertSame(ReadPlan::START, $plan->action);
		$this->assertSame(ReadPlan::REASON_MAILBOX_CHANGED, $plan->reason);
		$this->assertEquals(new CursorState('box', 7, 0), $plan->state);
	}

	public function testANewUidValidityStartsOver(): void {
		$plan = $this->cursor->plan(new CursorState('box', 7, 50), 'box', new MailboxStatus(8, 51));

		$this->assertSame(ReadPlan::START, $plan->action);
		$this->assertSame(ReadPlan::REASON_UIDVALIDITY_CHANGED, $plan->reason);
		$this->assertEquals(new CursorState('box', 8, 0), $plan->state);
	}

	public function testNothingAboveTheCursorIsUpToDate(): void {
		$state = new CursorState('box', 7, 50);

		$this->assertSame(ReadPlan::UP_TO_DATE, $this->cursor->plan($state, 'box', new MailboxStatus(7, 51))->action);
		$this->assertSame(ReadPlan::READ, $this->cursor->plan($state, 'box', new MailboxStatus(7, 52))->action);
	}

	public function testAServerThatDoesNotSayUidNextIsRead(): void {
		$plan = $this->cursor->plan(new CursorState('box', 7, 50), 'box', new MailboxStatus(7, null));

		$this->assertSame(ReadPlan::READ, $plan->action);
		$this->assertNull($plan->reason);
	}

	public function testTheFingerprintTellsMailboxesApartButNotHostCase(): void {
		$box = MailboxCursor::fingerprint('imap.example.com', 993, 'alice', 'INBOX');

		$this->assertSame($box, MailboxCursor::fingerprint('IMAP.Example.com', 993, 'alice', 'INBOX'));
		$this->assertNotSame($box, MailboxCursor::fingerprint('imap.example.com', 143, 'alice', 'INBOX'));
		$this->assertNotSame($box, MailboxCursor::fingerprint('imap.example.com', 993, 'bob', 'INBOX'));
		$this->assertNotSame($box, MailboxCursor::fingerprint('imap.example.com', 993, 'alice', 'Travel'));
	}

	/* ------------------------------------------------------------- advance */

	public function testMovesOverEverythingSettledIncludingGaps(): void {
		$advance = $this->cursor->advance(new CursorState('box', 7, 10), [12 => true, 11 => true, 19 => true], 3);

		$this->assertEquals(new CursorState('box', 7, 19), $advance->state);
		$this->assertNull($advance->giveUp);
	}

	public function testStopsBelowTheFirstFailure(): void {
		$advance = $this->cursor->advance(new CursorState('box', 7, 10), [11 => true, 12 => false, 13 => true], 3);

		$this->assertEquals(new CursorState('box', 7, 11, 12, 1), $advance->state);
		$this->assertNull($advance->giveUp);
	}

	public function testNothingExaminedMovesNothing(): void {
		$this->assertSame(10, $this->cursor->advance(new CursorState('box', 7, 10), [], 3)->state->uid);
	}

	public function testGivesUpOnTheSameUidAfterThreeRunsButDoesNotPassItYet(): void {
		$outcomes = [11 => false, 12 => true];
		$state = new CursorState('box', 7, 10);
		foreach ([1, 2] as $run) {
			$advance = $this->cursor->advance($state, $outcomes, 3);
			$this->assertNull($advance->giveUp, 'run ' . $run);
			$state = $advance->state;
		}

		$third = $this->cursor->advance($state, $outcomes, 3);
		$this->assertSame(11, $third->giveUp);
		// Only once it is in the ledger is it settled, and the cursor free to go.
		$this->assertSame(10, $third->state->uid);
		$this->assertEquals(new CursorState('box', 7, 12), $this->cursor->advance($state, [11 => true, 12 => true], 3)->state);
	}

	public function testTheCountStartsAgainForAnotherUid(): void {
		$advance = $this->cursor->advance(new CursorState('box', 7, 10, 11, 2), [11 => true, 12 => false], 3);

		$this->assertEquals(new CursorState('box', 7, 11, 12, 1), $advance->state);
		$this->assertNull($advance->giveUp);
	}

	public function testAFailureThatWentAwayIsForgotten(): void {
		$advance = $this->cursor->advance(new CursorState('box', 7, 10, 11, 2), [11 => true], 3);

		$this->assertEquals(new CursorState('box', 7, 11), $advance->state);
	}
}
