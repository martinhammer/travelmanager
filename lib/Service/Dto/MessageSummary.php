<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

use OCA\TravelManager\Db\ProcessedMessage;

/**
 * A message as a list shows it. The two bulky columns, the email text and the
 * model's response, are never read for a list; what the row needs to know about
 * them comes from the database as two flags.
 *
 * @psalm-import-type TravelManagerMessageSummary from \OCA\TravelManager\ResponseDefinitions
 */
final class MessageSummary implements \JsonSerializable {
	/**
	 * @param ProcessedMessage $message loaded without body_text and last_response
	 */
	public function __construct(
		private readonly ProcessedMessage $message,
		private readonly bool $canRetry,
		private readonly bool $hasResponse,
	) {
	}

	/**
	 * @return TravelManagerMessageSummary
	 */
	public function jsonSerialize(): array {
		$row = $this->message->jsonSerialize();
		unset($row['lastResponse']);
		$row['canRetry'] = $this->canRetry;
		$row['hasResponse'] = $this->hasResponse;
		return $row;
	}
}
