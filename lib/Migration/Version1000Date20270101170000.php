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

/** Changes the website has not confirmed yet, see WebsiteNoticeService. */
class Version1000Date20270101170000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('lr_web_notices')) {
			return null;
		}
		$t = $schema->createTable('lr_web_notices');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$t->addColumn('event_id', Types::BIGINT, ['notnull' => false]);
		$t->addColumn('deleted_reg', Types::STRING, ['notnull' => false, 'length' => 100]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$t->setPrimaryKey(['id']);
		return $schema;
	}
}
