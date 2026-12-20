<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service\Dto;

/**
 * What one request for messages asks for, validated: see ListQuery, the only
 * thing that should build one from request parameters.
 */
final class MessageListQuery {
	/**
	 * @param string $filter a message status, or all / attention / waiting / discarded
	 * @param string $direction asc or desc
	 */
	public function __construct(
		public readonly string $filter = 'all',
		public readonly string $sort = 'received',
		public readonly string $direction = 'desc',
		public readonly int $offset = 0,
		public readonly int $limit = 100,
	) {
	}
}
