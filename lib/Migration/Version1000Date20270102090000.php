<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use Closure;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Saved locations. The ones typed into events so far become the first entries. */
class Version1000Date20270102090000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lr_locations')) {
			$t = $schema->createTable('lr_locations');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('address', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('lat', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('lon', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('notes', Types::TEXT, ['notnull' => false]);
			$t->addColumn('on_website', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
		}
		$events = $schema->getTable('lr_events');
		if (!$events->hasColumn('location_id')) {
			$events->addColumn('location_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$events->addIndex(['location_id'], 'lr_events_location');
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$res = $qb->select($qb->func()->count('*'))->from('lr_locations')->executeQuery();
		$filled = (int)$res->fetchOne() > 0;
		$res->closeCursor();
		if ($filled) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$res = $qb->select('id', 'location')->from('lr_events')
			->where($qb->expr()->isNotNull('location'))->orderBy('start_date', 'DESC')->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		$ids = []; // the newest spelling names the location
		foreach ($rows as $row) {
			$name = LocationService::text($row['location'], 255);
			if ($name === null || !LocationService::isPlace($name)) {
				continue;
			}
			$key = LocationService::key($name);
			if (!isset($ids[$key])) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('lr_locations')->values([
					'name' => $qb->createNamedParameter($name),
					'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
					'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				])->executeStatement();
				$ids[$key] = $qb->getLastInsertId();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('lr_events')->set('location_id', $qb->createNamedParameter($ids[$key], IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}
}
