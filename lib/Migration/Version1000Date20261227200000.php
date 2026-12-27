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

/** Records of the same person share one membership. */
class Version1000Date20261227200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$children = $schema->getTable('lr_children');
		if (!$children->hasColumn('membership_id')) {
			$children->addColumn('membership_id', Types::BIGINT, ['notnull' => false]);
			$children->addIndex(['membership_id'], 'lr_child_memb_idx');
		}
		return $schema;
	}
}
