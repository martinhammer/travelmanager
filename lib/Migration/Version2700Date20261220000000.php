<?php

declare(strict_types=1);

namespace OCA\TravelManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Indexes for lists that are filtered, sorted and paged by the database, and for
 * the queue's instance-wide counts, which no existing index serves because they
 * all start with `user_id`.
 */
class Version2700Date20261220000000 extends SimpleMigrationStep {
	/** Index name => [table, columns]. */
	private const INDEXES = [
		// Queue housekeeping across all users.
		'tm_msg_status' => ['travelmanager_messages', ['status']],
		// The hourly budget's rolling count.
		'tm_task_created' => ['travelmanager_tasks', ['created_at']],
		// The Messages list's default order.
		'tm_msg_user_sent' => ['travelmanager_messages', ['user_id', 'sent_at']],
		// The calendar's range and the Bookings list's default order.
		'tm_book_user_start' => ['travelmanager_bookings', ['user_id', 'start_date']],
	];

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		foreach (self::INDEXES as $name => [$tableName, $columns]) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$table = $schema->getTable($tableName);
			if (!$table->hasIndex($name)) {
				$table->addIndex($columns, $name);
			}
		}

		return $schema;
	}
}
