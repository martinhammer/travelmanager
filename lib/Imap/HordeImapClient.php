<?php

declare(strict_types=1);

namespace OCA\TravelManager\Imap;

use Horde_Imap_Client;
use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Fetch_Query;
use Horde_Imap_Client_Ids;
use Horde_Imap_Client_Socket;
use Horde_Mime_Part;
use OCA\TravelManager\Exception\ImapException;
use OCA\TravelManager\Service\ConfigService;
use OCP\ICertificateManager;
use Psr\Log\LoggerInterface;

/**
 * Read-only IMAP consumer backed by Horde_Imap_Client (the same library the
 * Mail app uses, bundled here as a back-end-only dependency — see V3).
 *
 * The mailbox is opened in EXAMINE (read-only) mode and body parts are fetched
 * with `peek` so the \Seen flag is never set: the app never modifies the
 * mailbox (V6). Dedup is the caller's responsibility (app DB, by Message-ID).
 *
 * This class is a thin adapter over an untyped third-party library, hence the
 * blanket mixed-type suppressions.
 *
 * @psalm-suppress MixedAssignment
 * @psalm-suppress MixedMethodCall
 * @psalm-suppress MixedArgument
 * @psalm-suppress MixedReturnStatement
 * @psalm-suppress MixedInferredReturnType
 * @psalm-suppress MixedPropertyFetch
 * @psalm-suppress ArgumentTypeCoercion
 * @psalm-suppress PossiblyInvalidCast
 */
class HordeImapClient implements IImapClient {
	public function __construct(
		private LoggerInterface $logger,
		private ConfigService $configService,
		private ImapEndpointResolver $endpointResolver,
		private ICertificateManager $certificateManager,
	) {
	}

	public function verify(ImapConnection $connection): void {
		$client = $this->createSocket($connection);
		try {
			$client->login();
			// Opening read-only confirms the mailbox exists and is selectable.
			$client->openMailbox($connection->mailbox, Horde_Imap_Client::OPEN_READONLY);
		} catch (Horde_Imap_Client_Exception $e) {
			throw new ImapException('IMAP verification failed: ' . $this->describe($e, $connection), 0, $e);
		} finally {
			$this->logout($client);
		}
	}

	public function open(ImapConnection $connection): IMailboxSession {
		$client = $this->createSocket($connection);
		try {
			$client->openMailbox($connection->mailbox, Horde_Imap_Client::OPEN_READONLY);
		} catch (Horde_Imap_Client_Exception $e) {
			$this->logout($client);
			throw new ImapException('IMAP connection failed: ' . $this->describe($e, $connection), 0, $e);
		}
		return new HordeMailboxSession(
			$client,
			$connection->mailbox,
			$this->logger,
			fn (Horde_Imap_Client_Exception $e): string => $this->describe($e, $connection),
		);
	}

	public function fetchParts(ImapConnection $connection, int $uidValidity, int $uid, array $mimeIds): array {
		if ($mimeIds === []) {
			return [];
		}
		$client = $this->createSocket($connection);
		$mailbox = $connection->mailbox;
		try {
			$client->openMailbox($mailbox, Horde_Imap_Client::OPEN_READONLY);
			$status = $client->status($mailbox, Horde_Imap_Client::STATUS_UIDVALIDITY);
			if ((int)($status['uidvalidity'] ?? 0) !== $uidValidity) {
				throw new ImapException('The mailbox changed (UIDVALIDITY) since it was read, so the message cannot be found by its UID');
			}

			// The structure again, for each part's transfer encoding: the bytes
			// come back still encoded, and the part object is what decodes them.
			$query = new Horde_Imap_Client_Fetch_Query();
			$query->structure();
			foreach ($mimeIds as $mimeId) {
				// `peek` => do NOT set the \Seen flag (read-only, V6).
				$query->bodyPart($mimeId, ['peek' => true]);
			}
			$result = $client->fetch($mailbox, $query, ['ids' => new Horde_Imap_Client_Ids([$uid])]);

			$data = null;
			foreach ($result as $row) {
				$data = $row;
				break;
			}
			if ($data === null) {
				return [];
			}

			$structure = $data->getStructure();
			$structure->buildMimeIds();
			$parts = [];
			foreach ($mimeIds as $mimeId) {
				$part = $structure->getPart($mimeId);
				$raw = $data->getBodyPart($mimeId);
				if (!$part instanceof Horde_Mime_Part || $raw === null) {
					continue;
				}
				// One part that will not decode costs that part only.
				try {
					$part->setContents((string)$raw, ['encoding' => $data->getBodyPartDecode($mimeId)]);
					$parts[$mimeId] = (string)$part->getContents();
				} catch (\Throwable $e) {
					$this->logger->warning('Travel Manager: could not decode MIME part ' . $mimeId . ': ' . $e->getMessage());
				}
			}
			return $parts;
		} catch (Horde_Imap_Client_Exception $e) {
			throw new ImapException('IMAP fetch failed: ' . $this->describe($e, $connection), 0, $e);
		} finally {
			$this->logout($client);
		}
	}

	/**
	 * Build a useful message from a Horde IMAP exception. Horde's own
	 * getMessage() is often a generic translated string ("IMAP error reported by
	 * server."); the actual server response text is carried on the public
	 * `$details` property (e.g. the raw tagged NO/BAD response). Surface both.
	 *
	 * `$details` is declared `public $details;` (nullable at runtime) despite
	 * Horde's docblock typing it as string, hence the null-guard + suppressions.
	 *
	 * @psalm-suppress RedundantCastGivenDocblockType
	 * @psalm-suppress RedundantConditionGivenDocblockType
	 * @psalm-suppress DocblockTypeContradiction
	 */
	private function describe(Horde_Imap_Client_Exception $e, ImapConnection $connection): string {
		$message = $e->getMessage();
		$details = trim((string)($e->details ?? ''));
		if ($details !== '' && stripos($message, $details) === false) {
			$message .= ' — server said: ' . $details;
		}
		// A refused certificate surfaces as a bare connect failure: the TLS error
		// is a PHP warning Horde suppresses, leaving `[0]` as the details. Since
		// verification is new for servers that were working without it, say so.
		if ($e->getCode() === Horde_Imap_Client_Exception::SERVER_CONNECT
			&& strtolower($connection->security) !== ImapEndpoint::SECURITY_NONE
			&& $this->configService->isImapTlsVerified()) {
			$message .= ' — this can also mean the server\'s certificate could not be verified for '
				. $connection->host . '. A self-signed certificate needs its CA imported by the administrator'
				. ' (occ security:certificates:import).';
		}
		$code = $e->getCode();
		if ($code !== 0) {
			$message .= ' [code ' . $code . ']';
		}
		return $message;
	}

	/**
	 * A client for this connection, checked and pinned before anything is sent.
	 *
	 * Checked again here, not only on save: rows saved before the rules existed
	 * are still in the database, and cron dials every enrolled user.
	 *
	 * Horde's socket client turns certificate checks *off* unless told otherwise
	 * (`Horde\Socket\Client::__construct` merges `verify_peer => false` under the
	 * caller's context), so the context below is what verifies anything at all.
	 * The bundle is Nextcloud's own, the one its HTTP client uses, so a CA an
	 * admin imported with `occ security:certificates:import` is trusted here too.
	 *
	 * The host is dialled by the address the resolver checked, never by name
	 * (see ImapEndpointResolver), so the name goes in `peer_name`: that is what
	 * the certificate is verified against and what SNI sends.
	 *
	 * @throws ImapException when the endpoint is invalid or may not be reached
	 */
	private function createSocket(ImapConnection $connection): Horde_Imap_Client_Socket {
		$problem = ImapEndpoint::problem($connection->host, $connection->port, strtolower($connection->security));
		if ($problem !== null) {
			throw new ImapException($problem);
		}
		$address = $this->endpointResolver->resolve($connection->host);

		$secure = match (strtolower($connection->security)) {
			ImapEndpoint::SECURITY_SSL => 'ssl',
			ImapEndpoint::SECURITY_TLS => 'tls',
			default => false,
		};
		return new Horde_Imap_Client_Socket([
			'username' => $connection->user,
			'password' => $connection->password,
			'hostspec' => $address,
			'port' => $connection->port,
			'secure' => $secure,
			'timeout' => 20,
			'context' => ['ssl' => $this->sslContext($connection->host)],
		]);
	}

	/**
	 * @return array<string, bool|string>
	 */
	private function sslContext(string $host): array {
		$peerName = ImapEndpoint::ipLiteral($host) ?? $host;
		if (!$this->configService->isImapTlsVerified()) {
			return [
				'verify_peer' => false,
				'verify_peer_name' => false,
				'allow_self_signed' => true,
				'peer_name' => $peerName,
			];
		}
		$context = [
			'verify_peer' => true,
			'verify_peer_name' => true,
			'allow_self_signed' => false,
			'peer_name' => $peerName,
		];
		try {
			$context['cafile'] = $this->certificateManager->getAbsoluteBundlePath();
		} catch (\Throwable $e) {
			// Still verified, against the system's CA store instead.
			$this->logger->warning('Travel Manager: could not locate the certificate bundle, using the system CA store: ' . $e->getMessage());
		}
		return $context;
	}

	private function logout(Horde_Imap_Client_Socket $client): void {
		try {
			$client->logout();
		} catch (\Throwable $e) {
			$this->logger->debug('Travel Manager: IMAP logout failed: ' . $e->getMessage());
		}
	}
}
