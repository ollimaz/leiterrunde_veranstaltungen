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

/** Whether the website takes registrations, and where it shows the event. */
class Version1000Date20261228010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('lr_events');
		if (!$table->hasColumn('reg_off_at')) {
			$table->addColumn('reg_off_at', Types::BIGINT, ['notnull' => false]);
		}
		if (!$table->hasColumn('web_visibility')) {
			$table->addColumn('web_visibility', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'list']);
		}
		if (!$table->hasColumn('web_tags')) {
			$table->addColumn('web_tags', Types::STRING, ['notnull' => false, 'length' => 1000]);
		}
		return $schema;
	}
}
