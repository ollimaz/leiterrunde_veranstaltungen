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

/** @extends QBMapper<Child> */
class ChildMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_children', Child::class);
	}

	public function find(int $id): Child {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return Child[] */
	public function findForGuardian(int $guardianId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('guardian_id', $qb->createNamedParameter($guardianId, IQueryBuilder::PARAM_INT)))
			->orderBy('birthdate', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return Child[] lookup matches on normalized name + exact birthdate */
	public function findByLookup(string $nameNorm, string $birthdate): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('name_norm', $qb->createNamedParameter($nameNorm)))
			->andWhere($qb->expr()->eq('birthdate', $qb->createNamedParameter($birthdate)));
		return $this->findEntities($qb);
	}

	/** @return Child[] children whose retention deadline has passed */
	public function findDueForPurge(int $now, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('purge_after'))
			->andWhere($qb->expr()->lte('purge_after', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
