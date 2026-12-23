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

/** Registration start and pause, ticket types, member list. */
class Version1000Date20261223030000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$add = static function (string $table, string $column, string $type, array $options) use ($schema): void {
			$t = $schema->getTable($table);
			if (!$t->hasColumn($column)) {
				$t->addColumn($column, $type, ['notnull' => false] + $options);
			}
		};
		$add('lr_events', 'reg_start_at', Types::BIGINT, []);
		$add('lr_events', 'reg_paused_at', Types::BIGINT, []);
		$add('lr_events', 'tickets', Types::TEXT, []);
		$add('lr_registrations', 'ticket_id', Types::STRING, ['length' => 32]);
		$add('lr_registrations', 'ticket_label', Types::STRING, ['length' => 100]);
		$add('lr_registrations', 'price', Types::DECIMAL, ['precision' => 10, 'scale' => 2]);
		$add('lr_registrations', 'booking_id', Types::STRING, ['length' => 64]);
		$add('lr_membership_verif', 'member_number', Types::STRING, ['length' => 50]);

		if (!$schema->hasTable('lr_members')) {
			$table = $schema->createTable('lr_members');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('member_number', Types::STRING, ['notnull' => true, 'length' => 50]);
			$table->addColumn('number_norm', Types::STRING, ['notnull' => true, 'length' => 50]);
			$table->addColumn('first_name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('last_name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('birthdate', Types::STRING, ['notnull' => false, 'length' => 10]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['number_norm'], 'lr_members_num_idx');
		}

		$regs = $schema->getTable('lr_registrations');
		if (!$regs->hasIndex('lr_reg_booking_idx')) {
			$regs->addIndex(['event_id', 'booking_id'], 'lr_reg_booking_idx');
		}

		return $schema;
	}
}
