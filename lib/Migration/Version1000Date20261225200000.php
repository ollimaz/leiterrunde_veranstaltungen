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

/** Reasons the team gives when it rejects a membership or cancels a registration. */
class Version1000Date20261225200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$add = static function (string $table, string $column, string $type, array $options = []) use ($schema): void {
			$t = $schema->getTable($table);
			if (!$t->hasColumn($column)) {
				$t->addColumn($column, $type, ['notnull' => false] + $options);
			}
		};
		$add('lr_membership_verif', 'reject_reason', Types::STRING, ['length' => 500]);
		$add('lr_registrations', 'cancel_reason', Types::STRING, ['length' => 500]);
		// The website tells the family about a rejected membership once per registration.
		$add('lr_registrations', 'member_rejected_at', Types::BIGINT);
		$add('lr_registrations', 'member_reject_reason', Types::STRING, ['length' => 500]);

		return $schema;
	}
}
