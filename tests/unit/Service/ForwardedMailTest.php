<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Service\ForwardedMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** When an email was written, as opposed to when it reached the mailbox. Pure. */
final class ForwardedMailTest extends TestCase {
	private const ARRIVED = '2026-12-31 18:00';

	private static function header(string $sent, string $subject = 'Your booking'): string {
		return "From: Airline <no-reply@example.com>\nSent: $sent\nTo: Ola <ola@example.com>\nSubject: $subject\n\n";
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function emails(): array {
		$line = "________________________________\n";
		return [
			// subject, text, when it was written
			'sent directly' => ['Your booking', 'Dear traveller, thank you.', self::ARRIVED],
			'Outlook' => ['Fw: Your booking', $line . self::header('24 May 2026 16:45') . 'Hello', '2026-05-24 16:45'],
			'Outlook, the American way' => ['FW: Your booking', self::header('Sunday, May 24, 2026 4:45 PM'), '2026-05-24 16:45'],
			'Gmail' => ['Fwd: Your booking', "---------- Forwarded message ---------\nFrom: Airline <a@example.com>\nDate: Sun, May 24, 2026 at 12:05 AM\nSubject: Your booking\nTo: <ola@example.com>\n", '2026-05-24 00:05'],
			'Apple Mail' => ['Fwd: Your booking', "Begin forwarded message:\n\nFrom: Airline <a@example.com>\nSubject: Your booking\nDate: 24 May 2026 at 16:45:00 CEST\nTo: ola@example.com\n", '2026-05-24 16:45'],
			'quoted and in bold' => ['Fwd: Your booking', "> *From:* Airline\n>\n> *Sent:* 2026-05-24 16:45\n> *Subject:* Your booking\n", '2026-05-24 16:45'],
			'with a word of their own' => ['Fw: Your booking', "For the mailbox\n\n" . self::header('24 May 2026 16:45'), '2026-05-24 16:45'],
			'subject without the prefix' => ['Your booking', $line . self::header('24 May 2026 16:45'), '2026-05-24 16:45'],
			'forwarded twice' => ['Fw: Your booking', self::header('26 May 2026 08:00', 'Fwd: Your booking') . self::header('24 May 2026 16:45'), '2026-05-24 16:45'],
			'a reply quoting what it answers' => ['RE: Our stay', "We moved you to the 5th.\n\n" . self::header('24 May 2026 16:45'), self::ARRIVED],
			'that reply, forwarded' => ['Fw: RE: Our stay', self::header('26 May 2026 08:00', 'RE: Our stay') . "We moved you to the 5th.\n\n" . self::header('24 May 2026 16:45', 'Our stay'), '2026-05-26 08:00'],
			'a timetable is no header' => ['Fw: Your trip', "Journey\nFrom: Oslo\nDate: 24 May 2026\nTo: Bergen", self::ARRIVED],
			'a date in another language' => ['Fw: Your booking', self::header('24 mai 2026 16:45'), self::ARRIVED],
			'later than it arrived' => ['Fw: Your booking', self::header('24 May 2027 16:45'), self::ARRIVED],
		];
	}

	#[DataProvider('emails')]
	public function testWhenAnEmailWasWritten(string $subject, string $text, string $expected): void {
		$sentAt = ForwardedMail::sentAt(new \DateTime(self::ARRIVED . 'Z'), $subject, $text);

		self::assertSame($expected, $sentAt?->format('Y-m-d H:i'));
	}

	public function testAnEmailWithoutADate(): void {
		self::assertNull(ForwardedMail::sentAt(null, 'Your booking', 'Hello'));
		self::assertSame('2026-05-24', ForwardedMail::sentAt(null, 'Fw: x', self::header('24 May 2026 16:45'))?->format('Y-m-d'));
	}
}
