<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<EventFlyer> */
class EventFlyerMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_event_flyer', EventFlyer::class);
	}

	public function find(int $id): EventFlyer {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return EventFlyer[] */
	public function findForEvent(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->orderBy('uploaded_at', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return EventFlyer[] */
	public function findPending(int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from($this->getTableName(), 'f')
			->leftJoin('f', 'lr_events', 'e', $qb->expr()->eq('f.event_id', 'e.id'))
			->where($qb->expr()->eq('f.status', $qb->createNamedParameter(EventFlyer::STATUS_PENDING)))
			->andWhere($qb->expr()->isNull('e.archived_at'))
			->orderBy('f.uploaded_at', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function deleteForEvent(int $eventId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
