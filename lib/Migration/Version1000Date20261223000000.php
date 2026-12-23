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

class Version1000Date20261223000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_membership_verif')) {
			$table = $schema->createTable('lr_membership_verif');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('child_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('group_name', Types::STRING, ['notnull' => true, 'length' => 200]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'pending']);
			$table->addColumn('claim_source', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'sync']);
			$table->addColumn('claimed_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('verified_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('verified_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('confirmed_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('rejected_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('rejected_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('revoked_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('revoked_at', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['child_id'], 'lr_memv_child_uniq');
			$table->addIndex(['status'], 'lr_memv_status_idx');
		}

		if (!$schema->hasTable('lr_event_flyer')) {
			$table = $schema->createTable('lr_event_flyer');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('file_owner', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('file_name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('orig_name', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'pending']);
			$table->addColumn('uploaded_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('uploaded_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('reviewed_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('reviewed_at', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('review_note', Types::STRING, ['notnull' => false, 'length' => 500]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['event_id'], 'lr_flyer_event_idx');
			$table->addIndex(['status'], 'lr_flyer_status_idx');
		}

		return $schema;
	}
}
