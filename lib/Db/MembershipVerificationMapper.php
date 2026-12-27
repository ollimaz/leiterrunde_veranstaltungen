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

/**
 * One membership per person. A person can be stored in several families (the
 * parents register separately, or without consent to keep the data). child_id
 * names one of these records, the others point here with membership_id.
 *
 * @extends QBMapper<MembershipVerification>
 */
class MembershipVerificationMapper extends QBMapper {
	private const CHILDREN = 'lr_children';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_membership_verif', MembershipVerification::class);
	}

	public function find(int $id): MembershipVerification {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findForChild(int $childId): ?MembershipVerification {
		return $this->findForChildren([$childId])[$childId] ?? null;
	}

	private function findOwn(int $childId): ?MembershipVerification {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return int[] further records of the person this membership belongs to */
	public function linkedChildren(int $id): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(self::CHILDREN)
			->where($qb->expr()->eq('membership_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		$res = $qb->executeQuery();
		$ids = [];
		while (($v = $res->fetchOne()) !== false) {
			$ids[] = (int)$v;
		}
		$res->closeCursor();
		return $ids;
	}

	private function link(int $childId, ?int $membershipId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::CHILDREN)
			->set('membership_id', $qb->createNamedParameter($membershipId, $membershipId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** This record of the person uses $row from now on, instead of what it had. */
	public function share(MembershipVerification $row, int $childId): void {
		if ($row->getChildId() === $childId) {
			return;
		}
		$this->deleteForChild($childId);
		$this->link($childId, $row->getId());
	}

	/** Two memberships of one person become $into; every record that used $from uses $into. */
	public function absorb(MembershipVerification $from, MembershipVerification $into): void {
		$this->db->beginTransaction();
		try {
			foreach ([$from->getChildId(), ...$this->linkedChildren($from->getId())] as $childId) {
				$this->link($childId, $into->getId());
			}
			$this->delete($from);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return MembershipVerification[] pending and verified ones, oldest first */
	public function findOpen(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter(
				[MembershipVerification::STATUS_PENDING, MembershipVerification::STATUS_VERIFIED], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return MembershipVerification[] */
	public function findAll(int $limit = 2000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('claimed_at', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @return MembershipVerification[] memberships that were confirmed by the own member list */
	public function findVerifiedByList(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(MembershipVerification::STATUS_VERIFIED)))
			->andWhere($qb->expr()->eq('verified_by', $qb->createNamedParameter(MembershipVerification::VERIFIED_BY_LIST)));
		return $this->findEntities($qb);
	}

	/** The membership itself goes with the last record of the person. */
	public function deleteForChild(int $childId): void {
		$own = $this->findOwn($childId);
		if ($own === null) {
			$this->link($childId, null);
			return;
		}
		$heir = $this->linkedChildren($own->getId())[0] ?? null;
		if ($heir === null) {
			$this->delete($own);
			return;
		}
		$this->link($heir, null);
		$own->setChildId($heir);
		$this->update($own);
	}

	/**
	 * @param int[] $ids ids of children
	 * @return array<int, MembershipVerification> by child; records of the same person share one
	 */
	public function findForChildren(array $ids): array {
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('child_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->findEntities($qb) as $row) {
				$out[$row->getChildId()] = $row;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'membership_id')->from(self::CHILDREN)
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNotNull('membership_id'));
			$res = $qb->executeQuery();
			$links = [];
			while ($link = $res->fetch()) {
				$links[(int)$link['id']] = (int)$link['membership_id'];
			}
			$res->closeCursor();
			if ($links === []) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter(array_values(array_unique($links)), IQueryBuilder::PARAM_INT_ARRAY)));
			$shared = [];
			foreach ($this->findEntities($qb) as $row) {
				$shared[$row->getId()] = $row;
			}
			foreach ($links as $childId => $id) {
				if (isset($shared[$id])) {
					$out[$childId] ??= $shared[$id];
				}
			}
		}
		return $out;
	}
}
