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

/** The folders of an event in Files, and the link for photos from the parents. */
class Version1000Date20261228120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('lr_events');
		foreach (['action_folder_id', 'photo_folder_id'] as $column) {
			if (!$table->hasColumn($column)) {
				$table->addColumn($column, Types::BIGINT, ['notnull' => false]);
			}
		}
		if (!$table->hasColumn('photo_share_id')) {
			$table->addColumn('photo_share_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		return $schema;
	}
}
