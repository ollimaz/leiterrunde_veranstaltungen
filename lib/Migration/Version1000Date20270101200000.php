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
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Whose names the website shows, see TeamService. */
class Version1000Date20270101200000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('lr_events');
		if (!$table->hasColumn('web_team')) {
			$table->addColumn('web_team', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'leaders']);
		}
		return $schema;
	}

	/** One of the suggested roles was in English by mistake. */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('lr_event_team')
			->set('role', $qb->createNamedParameter('Küche'))
			->where($qb->expr()->eq('role', $qb->createNamedParameter('Kitchen')));
		$qb->executeStatement();
	}
}
