<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Regular meetups, see MeetupService. */
class Version1000Date20270102150000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_meetups')) {
			return null;
		}
		$t = $schema->createTable('lr_meetups');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 200]);
		$t->addColumn('description', Types::TEXT, ['notnull' => false]);
		$t->addColumn('start_date', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('repeat_until', Types::STRING, ['notnull' => false, 'length' => 10]);
		$t->addColumn('freq', Types::STRING, ['notnull' => true, 'length' => 20]);
		$t->addColumn('start_time', Types::STRING, ['notnull' => false, 'length' => 5]);
		$t->addColumn('end_time', Types::STRING, ['notnull' => false, 'length' => 5]);
		$t->addColumn('breaks', Types::TEXT, ['notnull' => false]);
		$t->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 255]);
		$t->addColumn('location_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$t->addColumn('age_min', Types::INTEGER, ['notnull' => false]);
		$t->addColumn('age_max', Types::INTEGER, ['notnull' => false]);
		$t->addColumn('contact', Types::STRING, ['notnull' => false, 'length' => 200]);
		$t->addColumn('on_website', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		return $schema;
	}
}
