<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\LeiterrundeVeranstaltungen\Service\TicketService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<Registration> */
class RegistrationMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_registrations', Registration::class);
	}

	public function find(int $id): Registration {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return Registration[] */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return Registration[] */
	public function findForEvent(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return Registration[] */
	public function findForChild(int $childId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('child_id', $qb->createNamedParameter($childId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/** @return Registration[] */
	public function findForGuardian(int $guardianId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('guardian_id', $qb->createNamedParameter($guardianId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/** @return Registration[] registrations that were made together, oldest first */
	public function findForBooking(int $eventId, string $bookingId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('booking_id', $qb->createNamedParameter($bookingId)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Pending registrations whose event no longer has an active pre-sale.
	 * @return Registration[]
	 */
	public function findPendingDue(string $currentDate, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')->from($this->getTableName(), 'r')
			->innerJoin('r', 'lr_events', 'e', 'r.event_id = e.id')
			->where($qb->expr()->eq('r.status', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('e.presale_enabled', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)),
				$qb->expr()->isNull('e.presale_until'),
				$qb->expr()->lt('e.presale_until', $qb->createNamedParameter($currentDate))
			))
			// Member tickets wait for the membership decision, not for the end of the pre-sale.
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('r.ticket_id'),
				$qb->expr()->neq('r.ticket_id', $qb->createNamedParameter(TicketService::MEMBER))
			))
			->orderBy('r.id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByRemote(int $eventId, string $remoteRegId): ?Registration {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('remote_reg_id', $qb->createNamedParameter($remoteRegId)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
