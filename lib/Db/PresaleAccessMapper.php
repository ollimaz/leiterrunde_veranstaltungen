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

/** @extends QBMapper<PresaleAccess> */
class PresaleAccessMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_presale_access', PresaleAccess::class);
	}

	public function find(int $id): PresaleAccess {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findPair(int $eventId, int $childId): ?PresaleAccess {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findActive(int $eventId, int $childId, int $now): ?PresaleAccess {
		$row = $this->findPair($eventId, $childId);
		if ($row === null || $row->getStatus() !== PresaleAccess::STATUS_ACTIVE || $row->getExpiresAt() <= $now) {
			return null;
		}
		return $row;
	}

	/** @return PresaleAccess[] */
	public function findForEvent(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->orderBy('expires_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return PresaleAccess[] */
	public function findForChild(int $childId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	public function deleteForChild(int $childId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteForEvent(int $eventId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
