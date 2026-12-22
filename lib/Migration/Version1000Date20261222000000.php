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

class Version1000Date20261222000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('lr_events')) {
			$table = $schema->getTable('lr_events');
			if (!$table->hasColumn('presale_enabled')) {
				$table->addColumn('presale_enabled', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
			}
			if (!$table->hasColumn('presale_until')) {
				$table->addColumn('presale_until', Types::DATE, ['notnull' => false]);
			}
			if (!$table->hasColumn('verification_valid_days')) {
				$table->addColumn('verification_valid_days', Types::INTEGER, ['notnull' => true, 'default' => 30]);
			}
		}

		if (!$schema->hasTable('lr_presale_access')) {
			$table = $schema->createTable('lr_presale_access');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('child_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'active']);
			$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('granted_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('granted_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('revoked_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('revoked_at', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['event_id', 'child_id'], 'lr_preacc_uniq');
			$table->addIndex(['child_id'], 'lr_preacc_child_idx');
			$table->addIndex(['status', 'expires_at'], 'lr_preacc_valid_idx');
		}

		return $schema;
	}
}
