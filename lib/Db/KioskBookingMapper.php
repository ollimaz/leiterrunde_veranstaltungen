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

/** @extends QBMapper<KioskBooking> */
class KioskBookingMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_kiosk_bookings', KioskBooking::class);
	}

	public function find(int $id): KioskBooking {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return KioskBooking[] newest first */
	public function findForEvent(int $eventId, ?int $registrationId = null, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')->setMaxResults($limit);
		if ($registrationId !== null) {
			$qb->andWhere($qb->expr()->eq('registration_id', $qb->createNamedParameter($registrationId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/** @return KioskBooking[] */
	public function findByRequest(string $requestId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId)));
		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $ids
	 * @return int[] those of the bookings that were taken back
	 */
	public function reversedAmong(array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('reverses_id')->from($this->getTableName())
			->where($qb->expr()->in('reverses_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[] = (int)$row['reverses_id'];
		}
		$result->closeCursor();
		return $out;
	}

	/** @return array<int, int> registration → balance in cents */
	public function balances(int $eventId): array {
		return $this->sums($eventId, 'registration_id');
	}

	/** @return array<int, int> registration → cents spent on this day */
	public function spentOn(int $eventId, string $day): array {
		return array_map(static fn (int $sum) => -$sum, $this->sums($eventId, 'registration_id', $day));
	}

	/** @return array<string, array<int, int>> day → registration → cents spent on this day */
	public function spentByDay(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('day', 'registration_id')->selectAlias($qb->func()->sum('amount'), 'total')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter(KioskBooking::PURCHASE)))
			->groupBy('day', 'registration_id');
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[$row['day']][(int)$row['registration_id']] = -(int)$row['total'];
		}
		$result->closeCursor();
		return $out;
	}

	/** @return array<string, int> kind → sum in cents */
	public function totals(int $eventId): array {
		return $this->sums($eventId, 'kind');
	}

	/** @return array<array-key, int> with a day: only what was bought on that day */
	private function sums(int $eventId, string $by, ?string $day = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($by)->selectAlias($qb->func()->sum('amount'), 'total')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->groupBy($by);
		if ($day !== null) {
			$qb->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter(KioskBooking::PURCHASE)))
				->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)));
		}
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[$row[$by]] = (int)$row['total'];
		}
		$result->closeCursor();
		return $out;
	}

	/** The sales stay for the cash records, but no longer say who bought something. */
	public function forgetRegistrations(int $eventId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('registration_id', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteForEvent(int $eventId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
