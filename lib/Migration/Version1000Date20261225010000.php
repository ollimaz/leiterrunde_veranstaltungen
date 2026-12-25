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

/** Kiosk per event: products, pocket money of the children, and limits for single days. All amounts in cents. */
class Version1000Date20261225010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$events = $schema->getTable('lr_events');
		if (!$events->hasColumn('kiosk_enabled')) {
			$events->addColumn('kiosk_enabled', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		}
		if (!$events->hasColumn('kiosk_daily_limit')) {
			$events->addColumn('kiosk_daily_limit', Types::BIGINT, ['notnull' => false]);
		}

		if (!$schema->hasTable('lr_kiosk_products')) {
			$table = $schema->createTable('lr_kiosk_products');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 100]);
			$table->addColumn('price', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$table->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['event_id'], 'lr_kprod_event_idx');
		}

		if (!$schema->hasTable('lr_kiosk_bookings')) {
			$table = $schema->createTable('lr_kiosk_bookings');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('registration_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			// Positive: the child has more money. The balance is the sum, it is stored nowhere else.
			$table->addColumn('amount', Types::BIGINT, ['notnull' => true]);
			// The day whose limit the purchase counts for. May differ from created_at.
			$table->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$table->addColumn('items', Types::TEXT, ['notnull' => false]);
			// Chosen by the browser for each booking, so a repeated request cannot book twice.
			$table->addColumn('request_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('reverses_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			// When it happened, if the till had no connection then. Empty: at created_at.
			$table->addColumn('offline_at', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['event_id', 'registration_id'], 'lr_kbook_event_idx');
			$table->addUniqueIndex(['request_id', 'registration_id'], 'lr_kbook_request_uniq');
			$table->addUniqueIndex(['reverses_id'], 'lr_kbook_reverse_uniq');
		}

		if (!$schema->hasTable('lr_kiosk_limits')) {
			$table = $schema->createTable('lr_kiosk_limits');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('registration_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			// Empty: no limit on this day.
			$table->addColumn('amount', Types::BIGINT, ['notnull' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['event_id'], 'lr_klimit_event_idx');
			$table->addUniqueIndex(['registration_id', 'day'], 'lr_klimit_day_uniq');
		}
		return $schema;
	}
}
