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

class Version1000Date20261126000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_guardians')) {
			$table = $schema->createTable('lr_guardians');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('email', Types::STRING, ['notnull' => false, 'length' => 320]);
			$table->addColumn('phone', Types::STRING, ['notnull' => false, 'length' => 100]);
			$table->addColumn('mobile', Types::STRING, ['notnull' => false, 'length' => 100]);
			$table->addColumn('street', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('house_number', Types::STRING, ['notnull' => false, 'length' => 30]);
			$table->addColumn('zip', Types::STRING, ['notnull' => false, 'length' => 20]);
			$table->addColumn('city', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('emergency_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('emergency_phone', Types::STRING, ['notnull' => false, 'length' => 100]);
			$table->addColumn('consent', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
			$table->addColumn('last_used_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('purge_after', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['email'], 'lr_guard_email_idx');
			$table->addIndex(['purge_after'], 'lr_guard_purge_idx');
		}

		if (!$schema->hasTable('lr_children')) {
			$table = $schema->createTable('lr_children');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('guardian_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('first_name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('last_name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('birthdate', Types::DATE, ['notnull' => true]);
			$table->addColumn('name_norm', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('link_state', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'confirmed']);
			$table->addColumn('purge_after', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['guardian_id'], 'lr_child_guard_idx');
			$table->addIndex(['name_norm', 'birthdate'], 'lr_child_lookup_idx');
			$table->addIndex(['purge_after'], 'lr_child_purge_idx');
		}

		if ($schema->hasTable('lr_registrations')) {
			$table = $schema->getTable('lr_registrations');
			if (!$table->hasColumn('child_id')) {
				$table->addColumn('child_id', Types::BIGINT, ['notnull' => false]);
				$table->addIndex(['child_id'], 'lr_reg_child_idx');
			}
			if (!$table->hasColumn('guardian_id')) {
				$table->addColumn('guardian_id', Types::BIGINT, ['notnull' => false]);
				$table->addIndex(['guardian_id'], 'lr_reg_guard_idx');
			}
		}

		if ($schema->hasTable('lr_events')) {
			$table = $schema->getTable('lr_events');
			if (!$table->hasColumn('event_type')) {
				$table->addColumn('event_type', Types::STRING, ['notnull' => true, 'length' => 40, 'default' => 'custom']);
			}
			if (!$table->hasColumn('audience')) {
				$table->addColumn('audience', Types::STRING, ['notnull' => false, 'length' => 10]);
			}
		}

		return $schema;
	}
}
