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

/** Archived events, and who took part in them. */
class Version1000Date20261228090000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$events = $schema->getTable('lr_events');
		if (!$events->hasColumn('archived_at')) {
			$events->addColumn('archived_at', Types::BIGINT, ['notnull' => false]);
		}
		if (!$schema->hasTable('lr_attendance')) {
			$t = $schema->createTable('lr_attendance');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('start_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('child_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('role', Types::STRING, ['notnull' => false, 'length' => 200]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['event_id'], 'lr_att_event_idx');
			$t->addIndex(['child_id'], 'lr_att_child_idx');
			$t->addIndex(['person_id'], 'lr_att_person_idx');
		}
		return $schema;
	}
}
