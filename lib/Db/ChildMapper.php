<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\AppFramework\Db\Entity;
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

	/** Without the child, nobody may be able to tell which events it visited. */
	public function delete(Entity $entity): Entity {
		$this->visits()->deleteForChild($entity->getId());
		return parent::delete($entity);
	}

	/** $double is about to be deleted because $keep is the same child. */
	public function handOverVisits(Child $double, Child $keep): void {
		$this->visits()->handOver($double->getId(), $keep->getId());
	}

	private function visits(): AttendanceMapper {
		return new AttendanceMapper($this->db);
	}

	/** @return Child[] */
	public function findForGuardian(int $guardianId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('guardian_id', $qb->createNamedParameter($guardianId, IQueryBuilder::PARAM_INT)))
			->orderBy('birthdate', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return Child[] */
	public function findAll(int $limit = 1000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('last_name', 'ASC')
			->addOrderBy('first_name', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @return Child[] confirmed, consenting children eligible for pre-sale verification */
	public function findPresaleCandidates(int $now, int $limit = 1000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.*')->from($this->getTableName(), 'c')
			->innerJoin('c', 'lr_guardians', 'g', 'c.guardian_id = g.id')
			->where($qb->expr()->eq('c.link_state', $qb->createNamedParameter(Child::LINK_CONFIRMED)))
			->andWhere($qb->expr()->eq('g.consent', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('c.purge_after'),
				$qb->expr()->gt('c.purge_after', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			))
			->orderBy('c.last_name', 'ASC')
			->addOrderBy('c.first_name', 'ASC')
			->setMaxResults($limit);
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

	/**
	 * @param int[] $ids
	 * @return Child[]
	 */
	public function findByIds(array $ids): array {
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			array_push($out, ...$this->findEntities($qb));
		}
		return $out;
	}
}
