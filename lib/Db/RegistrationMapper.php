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

	/** @return Registration[] without those of archived events */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')->from($this->getTableName(), 'r')
			->leftJoin('r', 'lr_events', 'e', $qb->expr()->eq('r.event_id', 'e.id'))
			->where($qb->expr()->isNull('e.archived_at'))
			->orderBy('r.id', 'DESC');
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
			// Here the team confirms every registration.
			->andWhere($qb->expr()->neq('e.confirmation', $qb->createNamedParameter(Event::CONFIRM_MANUAL)))
			// Member tickets wait for the membership decision, not for the end of the pre-sale.
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('r.ticket_id'),
				$qb->expr()->neq('r.ticket_id', $qb->createNamedParameter(TicketService::MEMBER))
			))
			->orderBy('r.id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Registrations known to the website that changed after the given position, oldest change first.
	 * @return array<int, array{registration: Registration, event_remote_id: string}>
	 */
	public function findChangedSince(int $since, int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')->selectAlias('e.remote_id', 'event_remote_id')->from($this->getTableName(), 'r')
			->innerJoin('r', 'lr_events', 'e', 'r.event_id = e.id')
			->where($qb->expr()->isNotNull('r.remote_reg_id'))
			->andWhere($qb->expr()->isNotNull('e.remote_id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->gt('r.updated_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX(
					$qb->expr()->eq('r.updated_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)),
					$qb->expr()->gt('r.id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT))
				)
			))
			->orderBy('r.updated_at', 'ASC')
			->addOrderBy('r.id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$remoteId = (string)$row['event_remote_id'];
			unset($row['event_remote_id']);
			$out[] = ['registration' => $this->mapRowToEntity($row), 'event_remote_id' => $remoteId];
		}
		$result->closeCursor();
		return $out;
	}

	/** Report all registrations of an event that the website may know as changed. */
	public function touchLinked(int $eventId, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('remote_reg_id'));
		$qb->executeStatement();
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
