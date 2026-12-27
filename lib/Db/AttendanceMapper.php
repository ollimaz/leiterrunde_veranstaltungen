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

/** @extends QBMapper<Attendance> */
class AttendanceMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_attendance', Attendance::class);
	}

	/** @return Attendance[] */
	public function findForEvent(int $eventId): array {
		return $this->findBy('event_id', [$eventId]);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, list<Attendance>> child → visits, oldest first
	 */
	public function findForChildren(array $ids): array {
		return self::grouped($this->findBy('child_id', $ids), 'getChildId');
	}

	/**
	 * @param int[] $ids
	 * @return array<int, list<Attendance>> person → visits, oldest first
	 */
	public function findForPersons(array $ids): array {
		return self::grouped($this->findBy('person_id', $ids), 'getPersonId');
	}

	public function deleteForChild(int $childId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Two records of the same child become one: visits both have count once. */
	public function handOver(int $fromChildId, int $toChildId): void {
		$visits = $this->findForChildren([$fromChildId, $toChildId]);
		$known = array_map(static fn (Attendance $a) => $a->getEventId(), $visits[$toChildId] ?? []);
		foreach ($visits[$fromChildId] ?? [] as $a) {
			if (in_array($a->getEventId(), $known, true)) {
				$this->delete($a);
				continue;
			}
			$a->setChildId($toChildId);
			$this->update($a);
		}
	}

	/** @return Attendance[] */
	private function findBy(string $column, array $ids): array {
		$out = [];
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in($column, $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('start_date', 'ASC')->addOrderBy('id', 'ASC');
			array_push($out, ...$this->findEntities($qb));
		}
		return $out;
	}

	private static function grouped(array $rows, string $getter): array {
		$out = [];
		foreach ($rows as $a) {
			$out[$a->$getter()][] = $a;
		}
		return $out;
	}
}
