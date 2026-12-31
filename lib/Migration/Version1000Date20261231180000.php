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

/** Consents of every registration, see ConsentService. */
class Version1000Date20261231180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$regs = $schema->getTable('lr_registrations');
		if (!$regs->hasColumn('photo_consent')) {
			$regs->addColumn('photo_consent', Types::STRING, ['notnull' => false, 'length' => 16]);
			$regs->addColumn('consents', Types::TEXT, ['notnull' => false]);
		}
		$events = $schema->getTable('lr_events');
		if (!$events->hasColumn('terms_url')) {
			$events->addColumn('terms_url', Types::STRING, ['notnull' => false, 'length' => 500]);
		}
		if (!$schema->hasTable('lr_consent_texts')) {
			$t = $schema->createTable('lr_consent_texts');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('version', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('content', Types::TEXT, ['notnull' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['version'], 'lr_consent_version');
		}
		return $schema;
	}
}
