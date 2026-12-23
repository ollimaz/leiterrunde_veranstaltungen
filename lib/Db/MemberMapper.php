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

/** @extends QBMapper<Member> */
class MemberMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_members', Member::class);
	}

	public function find(int $id): Member {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return Member[] */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('last_name', 'ASC')->addOrderBy('first_name', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return Member[] */
	public function findByNumber(string $numberNorm): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('number_norm', $qb->createNamedParameter($numberNorm)));
		return $this->findEntities($qb);
	}

	public function countAll(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName());
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	/**
	 * Write a member list in one step; a failure leaves the old list untouched.
	 * @param Member[] $members
	 */
	public function import(array $members, bool $replace): void {
		$this->db->beginTransaction();
		try {
			if ($replace) {
				$this->db->getQueryBuilder()->delete($this->getTableName())->executeStatement();
			}
			foreach ($members as $m) {
				$this->insert($m);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}
}
