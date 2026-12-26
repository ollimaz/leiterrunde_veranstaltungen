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

/** Who has which duty on which day, and entries of the day plan that belong to a duty. */
class Version1000Date20261226160000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$plan = $schema->getTable('lr_event_schedule');
		if (!$plan->hasColumn('duty')) {
			$plan->addColumn('duty', Types::STRING, ['notnull' => false, 'length' => 20]);
		}
		if (!$schema->hasTable('lr_event_duties')) {
			$t = $schema->createTable('lr_event_duties');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('duty', Types::STRING, ['notnull' => true, 'length' => 20]);
			$t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['event_id', 'day', 'duty'], 'lr_duty_day_uniq');
		}
		return $schema;
	}
}
