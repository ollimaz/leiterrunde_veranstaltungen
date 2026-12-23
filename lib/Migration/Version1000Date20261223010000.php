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

/** Familienname und weitere Notfallkontakte je Familie. */
class Version1000Date20261223010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('lr_guardians');
		if (!$table->hasColumn('family_name')) {
			$table->addColumn('family_name', Types::STRING, ['notnull' => false, 'length' => 255]);
		}
		if (!$table->hasColumn('emergency_extra')) {
			$table->addColumn('emergency_extra', Types::TEXT, ['notnull' => false]);
		}
		return $schema;
	}
}
