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

/** What happens on each day of an event. */
class Version1000Date20261226140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_event_schedule')) {
			return null;
		}
		$t = $schema->createTable('lr_event_schedule');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
		// Date and times as text, like the dates of the event: they mean the clock at the camp.
		$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('start_time', Types::STRING, ['notnull' => false, 'length' => 5]);
		$t->addColumn('end_time', Types::STRING, ['notnull' => false, 'length' => 5]);
		$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 200]);
		$t->addColumn('description', Types::TEXT, ['notnull' => false]);
		$t->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 200]);
		$t->addColumn('group_name', Types::STRING, ['notnull' => false, 'length' => 200]);
		$t->addColumn('person_ids', Types::TEXT, ['notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['event_id'], 'lr_sched_event_idx');
		return $schema;
	}
}
