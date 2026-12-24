<?php

declare(strict_types=1);

namespace Service;

use OCA\TravelManager\Imap\ImapEndpointResolver;
use OCA\TravelManager\Service\ConfigService;
use OCA\TravelManager\Service\Dto\CursorState;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Security\ICredentialsManager;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ConfigServiceTest extends TestCase {
	private IUserConfig&MockObject $userConfig;
	private ConfigService $service;

	protected function setUp(): void {
		$this->userConfig = $this->createMock(IUserConfig::class);
		$validator = $this->createMock(IRemoteHostValidator::class);
		$validator->method('isValid')->willReturnCallback(
			static fn (string $host): bool => !in_array($host, ['127.0.0.1', 'localhost'], true),
		);
		$this->service = new ConfigService(
			$this->createMock(IAppConfig::class),
			$this->userConfig,
			$this->createMock(IUserManager::class),
			$this->createMock(ICredentialsManager::class),
			$this->createMock(LoggerInterface::class),
			new ImapEndpointResolver($validator),
		);
	}

	public function testSavesAValidMailboxAddressNormalised(): void {
		$written = [];
		$this->userConfig->method('setValueString')->willReturnCallback(
			function (string $userId, string $app, string $key, string $value) use (&$written): bool {
				$written[$key] = $value;
				return true;
			},
		);
		$this->service->setUserSettings('alice', [
			'imapHost' => '  imap.example.com ',
			'imapPort' => 993,
			'imapSecurity' => 'SSL',
		]);
		$this->assertSame('imap.example.com', $written[ConfigService::USER_IMAP_HOST]);
		$this->assertSame('993', $written[ConfigService::USER_IMAP_PORT]);
		$this->assertSame('ssl', $written[ConfigService::USER_IMAP_SECURITY]);
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function refusedSettings(): array {
		return [
			'scheme in host' => [['imapHost' => 'tcp://127.0.0.1', 'imapPort' => 993, 'imapSecurity' => 'ssl']],
			'port zero' => [['imapHost' => 'imap.example.com', 'imapPort' => 0, 'imapSecurity' => 'ssl']],
			'unknown encryption' => [['imapHost' => 'imap.example.com', 'imapPort' => 993, 'imapSecurity' => 'plain']],
			'local literal' => [['imapHost' => '127.0.0.1', 'imapPort' => 993, 'imapSecurity' => 'ssl']],
			'local name' => [['imapHost' => 'localhost', 'imapPort' => 143, 'imapSecurity' => 'tls']],
			// Every stored message records it, so every one would fail to store.
			'over-long mailbox' => [['imapHost' => 'imap.example.com', 'imapPort' => 993, 'imapSecurity' => 'ssl', 'mailbox' => str_repeat('m', 256)]],
		];
	}

	/**
	 * @param array<string, mixed> $values
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedSettings')]
	public function testARefusedSaveWritesNothing(array $values): void {
		$this->userConfig->expects($this->never())->method('setValueString');
		$this->expectException(\InvalidArgumentException::class);
		$this->service->setUserSettings('alice', $values + ['imapUser' => 'alice', 'mailbox' => 'INBOX']);
	}

	public function testAnEmptyHostMayBeSavedAsUnconfigured(): void {
		$this->userConfig->expects($this->atLeastOnce())->method('setValueString');
		$this->service->setUserSettings('alice', ['imapHost' => '', 'imapPort' => 993, 'imapSecurity' => 'ssl']);
	}

	/** Config that remembers, for what is written and read back. */
	private function rememberConfig(): void {
		$stored = [];
		$this->userConfig->method('setValueString')->willReturnCallback(
			static function (string $userId, string $app, string $key, string $value) use (&$stored): bool {
				$stored[$userId][$key] = $value;
				return true;
			},
		);
		$this->userConfig->method('getValueString')->willReturnCallback(
			static function (string $userId, string $app, string $key, string $default = '') use (&$stored): string {
				return $stored[$userId][$key] ?? $default;
			},
		);
		$this->userConfig->method('deleteUserConfig')->willReturnCallback(
			static function (string $userId, string $app, string $key) use (&$stored): void {
				unset($stored[$userId][$key]);
			},
		);
	}

	public function testTheCheckIntervalIsKeptWithinADay(): void {
		$this->rememberConfig();
		foreach ([1 => 5, 5 => 5, 60 => 60, 1440 => 1440, 100000 => 1440] as $given => $kept) {
			$this->service->setUserSettings('alice', ['intervalMinutes' => $given]);
			$this->assertSame($kept, $this->service->getIntervalMinutes('alice'));
		}
	}

	public function testTheCursorIsReadBackAsWritten(): void {
		$this->rememberConfig();
		$this->assertNull($this->service->getCursor('alice'));

		$start = new CursorState('box', 7, 0);
		$this->service->startCursor('alice', $start);
		$this->assertEquals($start, $this->service->getCursor('alice'));

		$held = new CursorState('box', 7, 11, 12, 2);
		$this->assertTrue($this->service->moveCursor('alice', $start, $held));
		$this->assertEquals($held, $this->service->getCursor('alice'));
		$this->assertNull($this->service->getCursor('bob'));
	}

	public function testACursorResetDuringAReadIsNotWrittenBack(): void {
		$this->rememberConfig();
		$start = new CursorState('box', 7, 0);
		$this->service->startCursor('alice', $start);
		$this->service->setCursorBacklog('alice', 40);

		$this->service->resetCursor('alice');

		$this->assertFalse($this->service->moveCursor('alice', $start, new CursorState('box', 7, 20)));
		$this->assertNull($this->service->getCursor('alice'));
		$this->assertSame(0, $this->service->getCursorBacklog('alice'));
	}

	public function testSettingsSayHowReadingIsGoing(): void {
		$this->rememberConfig();
		$this->assertNull($this->service->getUserSettings('alice')->lastReadAt);

		$this->service->setLastReadAt('alice', 1_800_000_000);
		$this->service->setCursorBacklog('alice', 40);

		$settings = $this->service->getUserSettings('alice')->jsonSerialize();
		$this->assertSame('2027-01-15T08:00:00+00:00', $settings['lastReadAt']);
		$this->assertSame(40, $settings['backlog']);
	}
}
