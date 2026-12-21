<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

use OCA\TravelManager\AppInfo\Application;
use OCA\TravelManager\Db\ColumnText;
use OCA\TravelManager\Imap\ImapEndpoint;
use OCA\TravelManager\Imap\ImapEndpointResolver;
use OCA\TravelManager\Service\Dto\CursorState;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Security\ICredentialsManager;
use Psr\Log\LoggerInterface;

/**
 * Central access point for all app and per-user configuration, plus the
 * encrypted IMAP credential. Secrets only ever live in ICredentialsManager,
 * never in app/user config (see brief §6).
 *
 * Per-user values go through OCP\Config\IUserConfig (NC 33+ replaced the now
 * deprecated OCP\IConfig::*UserValue methods); values are stored as strings to
 * keep the wire-format stable. searchUsersByValueString() gives us the
 * enrolled-user fan-out.
 */
class ConfigService {
	private const CREDENTIAL_KEY = Application::APP_ID . '_imap_password';

	// App-level (admin) keys.
	//
	// NOT 'enabled': that key is reserved by the server, which records whether an
	// app is enabled at `oc_appconfig(<app>, 'enabled')` as the string 'yes'/'no'.
	// Writing our own flag there rewrote both the value and its declared type, and
	// core reads every app's `enabled` as a string from
	// `OC\AppConfig::getAppInstalledVersions()` — which runs during bootstrap, via
	// Memcache\Factory::getGlobalPrefix() building OC\User\Manager. A bool-typed
	// row therefore threw AppConfigTypeConflictException on *every* request, web
	// and occ alike, taking the whole instance down hard enough that the container
	// entrypoint mistook it for an uninstalled server. See
	// Version2500Date20260918000000 for the repair.
	public const APP_PIPELINE_ENABLED = 'pipeline_enabled';
	// How many new messages one mailbox read stores. The stored key keeps its
	// old name — renaming it would take a migration for no behavioural gain — but
	// it is no longer a rate limit of any kind: reading and sending to the model
	// are separate steps now, and the two settings below govern the second.
	public const APP_FETCH_PER_RUN = 'rate_limit_per_run';
	// Our tasks waiting in Task Processing at once, instance-wide. Replaces
	// `local_concurrency`, which promised a bound on "concurrent local-model
	// extractions" that nothing enforced — and which no app could enforce,
	// since how many tasks *run* at once is the server's worker count.
	public const APP_MAX_IN_FLIGHT = 'max_in_flight';
	// Tasks we start per rolling hour, instance-wide; 0 = unlimited. A cap alone
	// never slows anything down, and an external provider's limit is a rate.
	public const APP_MAX_PER_HOUR = 'max_per_hour';
	// Whether the text of PDF attachments is sent with the email. On by default:
	// some booking emails carry the itinerary nowhere else. Namespaced, never
	// a bare 'enabled' — see above.
	public const APP_PDF_ATTACHMENTS = 'pdf_attachments_enabled';
	// Whether IMAP server certificates are verified. On unless an admin turns
	// it off: Horde's socket client defaults to *not* verifying, so without
	// this the mailbox password went to whoever answered the name. The way to
	// trust a self-signed server is importing its CA (occ
	// security:certificates:import); this is the opt-out where that cannot be
	// done, as Mail's `app.mail.verify-tls-peer` is.
	public const APP_IMAP_VERIFY_TLS = 'imap_verify_tls';

	public const DEFAULT_FETCH_PER_RUN = 20;
	public const DEFAULT_MAX_IN_FLIGHT = 2;
	public const DEFAULT_MAX_PER_HOUR = 60;

	// Per-user keys.
	public const USER_ENABLED = 'enabled';
	public const USER_IMAP_HOST = 'imap_host';
	public const USER_IMAP_PORT = 'imap_port';
	public const USER_IMAP_SECURITY = 'imap_security';
	public const USER_IMAP_USER = 'imap_user';
	public const USER_MAILBOX = 'mailbox';
	public const USER_INTERVAL = 'interval_minutes';
	// The Message-ID whose PDF is being read right now, cleared afterwards. Still
	// set at the start of a run means the last one died inside that PDF.
	public const USER_PDF_READING = 'pdf_reading';

	// How far the mailbox has been read (MailboxCursor). Here rather than in a
	// table: one small record per user, about one server's UIDs, and it must not
	// travel in a backup — an account without it is simply read from the start.
	private const USER_CURSOR_MAILBOX = 'cursor_mailbox';
	private const USER_CURSOR_UID_VALIDITY = 'cursor_uid_validity';
	private const USER_CURSOR_UID = 'cursor_uid';
	// "<uid>:<runs>" while one message keeps failing, else empty.
	private const USER_CURSOR_STUCK = 'cursor_stuck';
	private const USER_CURSOR_BACKLOG = 'cursor_backlog';
	private const USER_LAST_READ_AT = 'last_read_at';

	public const DEFAULT_INTERVAL_MINUTES = 15;
	/** The dispatcher's own tick; nothing is read more often. */
	public const MIN_INTERVAL_MINUTES = 5;
	public const MAX_INTERVAL_MINUTES = 1440;

	public function __construct(
		private IAppConfig $appConfig,
		private IUserConfig $userConfig,
		private IUserManager $userManager,
		private ICredentialsManager $credentialsManager,
		private LoggerInterface $logger,
		private ImapEndpointResolver $endpointResolver,
	) {
	}

	/* ---------------------------------------------------------------- admin */

	/** Global feature flag — the whole pipeline is off unless this is true. */
	public function isFeatureEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::APP_PIPELINE_ENABLED, false);
	}

	public function setFeatureEnabled(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::APP_PIPELINE_ENABLED, $enabled);
	}

	/** How many new messages one mailbox read stores, per user. */
	public function getFetchPerRun(): int {
		return $this->appConfig->getValueInt(Application::APP_ID, self::APP_FETCH_PER_RUN, self::DEFAULT_FETCH_PER_RUN);
	}

	public function setFetchPerRun(int $value): void {
		$this->appConfig->setValueInt(Application::APP_ID, self::APP_FETCH_PER_RUN, max(1, $value));
	}

	/** At most this many of our extractions waiting on the model at once; at least 1. */
	public function getMaxInFlight(): int {
		return max(1, $this->appConfig->getValueInt(Application::APP_ID, self::APP_MAX_IN_FLIGHT, self::DEFAULT_MAX_IN_FLIGHT));
	}

	public function setMaxInFlight(int $value): void {
		// Never 0: a cap of nothing stops the pipeline with no error anywhere to
		// explain it. Turning extraction off is what the feature flag is for.
		$this->appConfig->setValueInt(Application::APP_ID, self::APP_MAX_IN_FLIGHT, max(1, $value));
	}

	/** At most this many extractions started per rolling hour; 0 means unlimited. */
	public function getMaxPerHour(): int {
		return max(0, $this->appConfig->getValueInt(Application::APP_ID, self::APP_MAX_PER_HOUR, self::DEFAULT_MAX_PER_HOUR));
	}

	public function setMaxPerHour(int $value): void {
		$this->appConfig->setValueInt(Application::APP_ID, self::APP_MAX_PER_HOUR, max(0, $value));
	}

	/** Whether PDF attachments are read and sent to the model with the email. */
	public function isPdfAttachmentsEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::APP_PDF_ATTACHMENTS, true);
	}

	public function setPdfAttachmentsEnabled(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::APP_PDF_ATTACHMENTS, $enabled);
	}

	/** Whether IMAP server certificates are verified; on by default. */
	public function isImapTlsVerified(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::APP_IMAP_VERIFY_TLS, true);
	}

	public function setImapTlsVerified(bool $verified): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::APP_IMAP_VERIFY_TLS, $verified);
	}

	/* ----------------------------------------------------------------- user */

	/**
	 * The message whose PDF this user's ingestion was reading when it last
	 * stopped, or null. A PHP fatal error (memory, time) is out of reach of any
	 * catch, so this is how the next run finds out where the last one died.
	 */
	public function getPdfReading(string $userId): ?string {
		$value = $this->userConfig->getValueString($userId, Application::APP_ID, self::USER_PDF_READING, '');
		return $value === '' ? null : $value;
	}

	public function setPdfReading(string $userId, ?string $messageId): void {
		if ($messageId === null) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::USER_PDF_READING);
			return;
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_PDF_READING, $messageId);
	}

	public function getUserSettings(string $userId): UserSettings {
		$lastReadAt = $this->getLastReadAt($userId);
		return new UserSettings(
			$this->isUserEnabled($userId),
			$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_IMAP_HOST, ''),
			(int)$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_IMAP_PORT, '993'),
			$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_IMAP_SECURITY, 'ssl'),
			$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_IMAP_USER, ''),
			$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_MAILBOX, 'INBOX'),
			$this->getIntervalMinutes($userId),
			$this->hasImapPassword($userId),
			$lastReadAt === null ? null : gmdate(\DateTimeInterface::ATOM, $lastReadAt),
			$this->getCursorBacklog($userId),
		);
	}

	/** The user's own switch alone, without reading the stored credential. */
	public function isUserEnabled(string $userId): bool {
		return $this->userConfig->getValueString($userId, Application::APP_ID, self::USER_ENABLED, '0') === '1';
	}

	public function setUserEnabled(string $userId, bool $enabled): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_ENABLED, $enabled ? '1' : '0');
	}

	/**
	 * Persist the non-secret IMAP/account settings for a user.
	 *
	 * The mailbox address is validated before anything is written, so a refused
	 * save changes nothing. The same rules run again before every connection
	 * (`HordeImapClient`), because values saved before they existed are still
	 * in the database.
	 *
	 * @param array<string, mixed> $values
	 * @throws \InvalidArgumentException when the host, port, encryption or
	 *                                   mailbox name is not one the app will use;
	 *                                   the message is written for the user
	 */
	public function setUserSettings(string $userId, array $values): void {
		$host = isset($values['imapHost']) ? trim((string)$values['imapHost']) : null;
		$port = isset($values['imapPort']) ? (int)$values['imapPort'] : null;
		$security = isset($values['imapSecurity']) ? strtolower(trim((string)$values['imapSecurity'])) : null;
		// An empty host is how an unconfigured mailbox looks, so it may be saved;
		// it is refused only when something tries to connect to it.
		$problem = ($host === null || $host === '' ? null : ImapEndpoint::hostProblem($host))
			?? ($port === null ? null : ImapEndpoint::portProblem($port))
			?? ($security === null ? null : ImapEndpoint::securityProblem($security))
			// Every stored message records its mailbox, so one too long for that
			// column would make every message of every read fail to store.
			?? (isset($values['mailbox']) && !ColumnText::fits((string)$values['mailbox'])
				? 'The mailbox name must be at most ' . ColumnText::VARCHAR . ' characters.'
				: null);
		if ($problem !== null) {
			throw new \InvalidArgumentException($problem);
		}
		if ($host !== null && $host !== '' && !$this->endpointResolver->isAllowedBeforeLookup($host)) {
			throw new \InvalidArgumentException(ImapEndpointResolver::localMessage($host));
		}

		if ($host !== null) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_IMAP_HOST, $host);
		}
		if ($port !== null) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_IMAP_PORT, (string)$port);
		}
		if ($security !== null) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_IMAP_SECURITY, $security);
		}
		if (isset($values['imapUser'])) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_IMAP_USER, (string)$values['imapUser']);
		}
		if (isset($values['mailbox'])) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_MAILBOX, (string)$values['mailbox']);
		}
		if (isset($values['intervalMinutes'])) {
			$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_INTERVAL, (string)self::clampInterval((int)$values['intervalMinutes']));
		}
	}

	/* --------------------------------------------------------------- cursor */

	/** How often the user wants the mailbox checked for new mail. */
	public function getIntervalMinutes(string $userId): int {
		// Clamped on the way out too: older versions saved any value above 5.
		return self::clampInterval((int)$this->userConfig->getValueString(
			$userId, Application::APP_ID, self::USER_INTERVAL, (string)self::DEFAULT_INTERVAL_MINUTES,
		));
	}

	private static function clampInterval(int $minutes): int {
		return min(self::MAX_INTERVAL_MINUTES, max(self::MIN_INTERVAL_MINUTES, $minutes));
	}

	/** When the last mailbox read started, whether or not it worked; null when never. */
	public function getLastReadAt(string $userId): ?int {
		$value = $this->userConfig->getValueString($userId, Application::APP_ID, self::USER_LAST_READ_AT, '');
		return $value === '' ? null : (int)$value;
	}

	public function setLastReadAt(string $userId, int $time): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_LAST_READ_AT, (string)$time);
	}

	/** Messages known to be in the mailbox that no read has looked at yet. */
	public function getCursorBacklog(string $userId): int {
		return (int)$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_CURSOR_BACKLOG, '0');
	}

	public function setCursorBacklog(string $userId, int $messages): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_CURSOR_BACKLOG, (string)$messages);
	}

	/** Null when this mailbox was never read, or the cursor was reset. */
	public function getCursor(string $userId): ?CursorState {
		$fingerprint = $this->userConfig->getValueString($userId, Application::APP_ID, self::USER_CURSOR_MAILBOX, '');
		if ($fingerprint === '') {
			return null;
		}
		$stuck = explode(':', $this->userConfig->getValueString($userId, Application::APP_ID, self::USER_CURSOR_STUCK, ''));
		return new CursorState(
			$fingerprint,
			(int)$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_CURSOR_UID_VALIDITY, '0'),
			(int)$this->userConfig->getValueString($userId, Application::APP_ID, self::USER_CURSOR_UID, '0'),
			(int)$stuck[0],
			(int)($stuck[1] ?? 0),
		);
	}

	/** Begin a new cursor, replacing any other. */
	public function startCursor(string $userId, CursorState $state): void {
		// The UID first: these are separate writes, and stopping between them must
		// not leave the new mailbox with the old one's position.
		$this->writeCursorPosition($userId, $state);
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_CURSOR_UID_VALIDITY, (string)$state->uidValidity);
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_CURSOR_MAILBOX, $state->fingerprint);
	}

	/**
	 * Move the cursor, **only if it is still where this read found it**.
	 *
	 * "Wipe my data" or a restore during the read removes the very rows the new
	 * position stands for, and resets the cursor; writing it back would hide that
	 * mail for good. Not moving is always safe: the mail is looked at again.
	 */
	public function moveCursor(string $userId, CursorState $from, CursorState $to): bool {
		$this->userConfig->clearCache($userId);
		if ($this->getCursor($userId) != $from) {
			return false;
		}
		$this->writeCursorPosition($userId, $to);
		return true;
	}

	private function writeCursorPosition(string $userId, CursorState $state): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, self::USER_CURSOR_UID, (string)$state->uid);
		$this->userConfig->setValueString(
			$userId, Application::APP_ID, self::USER_CURSOR_STUCK,
			$state->stuckUid === 0 ? '' : (string)$state->stuckUid . ':' . (string)$state->stuckRuns,
		);
	}

	/**
	 * Read the mailbox from the start next time. For whatever removes ledger
	 * rows: the cursor says everything below it is in the ledger, so without
	 * this the removed mail would never be read again.
	 */
	public function resetCursor(string $userId): void {
		foreach ([
			self::USER_CURSOR_MAILBOX,
			self::USER_CURSOR_UID_VALIDITY,
			self::USER_CURSOR_UID,
			self::USER_CURSOR_STUCK,
			self::USER_CURSOR_BACKLOG,
		] as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
	}

	/**
	 * Enumerate the users who have enabled Travel Manager. Used by the
	 * dispatcher to fan out per-user jobs.
	 *
	 * @return string[] user ids
	 */
	public function getEnabledUserIds(): array {
		return iterator_to_array(
			$this->userConfig->searchUsersByValueString(Application::APP_ID, self::USER_ENABLED, '1'),
			false,
		);
	}

	/* ----------------------------------------------------------- credential */

	public function setImapPassword(string $userId, string $password): void {
		$this->credentialsManager->store($userId, self::CREDENTIAL_KEY, $password);
	}

	/**
	 * The stored app password, or null when there is not a usable one.
	 *
	 * "Not usable" includes a credential that will not decrypt. `ICredentialsManager`
	 * decrypts with the instance's `secret`, so if that is ever regenerated — a
	 * botched restore, a re-run installer — every stored credential becomes
	 * undecryptable and `Crypto::decrypt` throws `HMAC does not match`. Left
	 * uncaught that throw reaches `PersonalSettings::getForm()` through
	 * `hasImapPassword()`, and the panel 500s: the one screen the user needs in
	 * order to re-enter the password is the one the unreadable password takes
	 * away. Treating it as absent is both honest — we have no password we can use
	 * — and the state the UI already knows how to offer a fix for, since saving
	 * overwrites the unreadable value.
	 *
	 * Deliberately *not* deleted here. A getter that writes is a trap for the next
	 * reader, and the row costs nothing while it waits to be overwritten.
	 */
	public function getImapPassword(string $userId): ?string {
		try {
			/** @var string|null $value */
			$value = $this->credentialsManager->retrieve($userId, self::CREDENTIAL_KEY);
		} catch (\Throwable $e) {
			// Warning, not error: nothing is broken that re-entering the password
			// will not fix. Logged at all because a whole instance losing its
			// `secret` is worth one line of explanation in the log — otherwise the
			// password merely appears to have unset itself.
			$this->logger->warning(
				'Travel Manager: stored IMAP password for ' . $userId
				. ' could not be decrypted and is being treated as unset'
				. ' (the instance secret may have changed); the user must re-enter it',
				['exception' => $e],
			);
			return null;
		}
		return ($value === null || $value === '') ? null : $value;
	}

	public function hasImapPassword(string $userId): bool {
		return $this->getImapPassword($userId) !== null;
	}

	public function deleteImapPassword(string $userId): void {
		$this->credentialsManager->delete($userId, self::CREDENTIAL_KEY);
	}

	public function userExists(string $userId): bool {
		return $this->userManager->userExists($userId);
	}
}
