<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Log of family-data reads and standing restrictions, to notice and slow unusual access. */
class Version1000Date20261225040000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_activity_reads')) {
			$table = $schema->createTable('lr_activity_reads');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			// 'web' = the website channel, 'user' = a signed-in Nextcloud account.
			$table->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 8]);
			// For 'web' a fixed label, for 'user' the account id.
			$table->addColumn('actor', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('family_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['channel', 'actor', 'created_at'], 'lr_act_actor_idx');
			$table->addIndex(['created_at'], 'lr_act_time_idx');
		}

		if (!$schema->hasTable('lr_activity_locks')) {
			$table = $schema->createTable('lr_activity_locks');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 8]);
			$table->addColumn('actor', Types::STRING, ['notnull' => true, 'length' => 64]);
			// 0 normal, 1 watch, 2 slow, 3 locked.
			$table->addColumn('stage', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('hits', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('cleared_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('cleared_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['channel', 'actor', 'cleared_at'], 'lr_actlock_idx');
		}

		return $schema;
	}
}
