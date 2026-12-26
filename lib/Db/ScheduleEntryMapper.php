<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<ScheduleEntry> */
class ScheduleEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_event_schedule', ScheduleEntry::class);
	}

	/** Only finds the entry if it belongs to this event. */
	public function findInEvent(int $id, int $eventId): ScheduleEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return ScheduleEntry[] by day and time, entries without a time first */
	public function findForEvent(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$rows = $this->findEntities($qb);
		// Databases disagree on where NULL belongs, so the order is made here.
		usort($rows, static fn ($a, $b) => [$a->getDay(), $a->getStartTime() ?? '', $a->getId()] <=> [$b->getDay(), $b->getStartTime() ?? '', $b->getId()]);
		return $rows;
	}

	public function deleteForEvent(int $eventId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
