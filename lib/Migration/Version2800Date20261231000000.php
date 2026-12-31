<?php

declare(strict_types=1);

namespace OCA\TravelManager\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What a later email says about a booking the user already has: one row per email
 * and booking, waiting for the user to apply or reject it. See
 * docs/follow-up-emails-spec.md, §3.1.
 *
 * Not a foreign key, as elsewhere in this app: whatever deletes a booking for good
 * deletes its rows here in the same transaction.
 */
class Version2800Date20261231000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if ($schema->hasTable('travelmanager_updates')) {
			return null;
		}
		$table = $schema->createTable('travelmanager_updates');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('booking_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('source_message_id', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('sent_at', Types::DATETIME, ['notnull' => true]);
		$table->addColumn('extracted', Types::TEXT, ['notnull' => true]);
		$table->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'pending']);
		$table->addColumn('reason', Types::STRING, ['notnull' => false, 'length' => 32]);
		$table->addColumn('changes', Types::TEXT, ['notnull' => false]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => false]);
		$table->addColumn('decided_at', Types::DATETIME, ['notnull' => false]);
		/** @psalm-suppress DeprecatedMethod Canonical Nextcloud migration API; the runtime Table is Nextcloud's own dbal, doctrine/dbal is a dev-only type stub. */
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'booking_id', 'state'], 'tm_upd_user_booking');
		$table->addIndex(['user_id', 'source_message_id'], 'tm_upd_user_message');

		return $schema;
	}
}
