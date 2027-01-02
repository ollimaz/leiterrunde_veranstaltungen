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

/** @extends QBMapper<Event> */
class EventMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_events', Event::class);
	}

	/** Archived events are gone for the app: they are only found with the methods for the archive. */
	public function find(int $id): Event {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('archived_at'));
		return $this->findEntity($qb);
	}

	public function findArchivedById(int $id): Event {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('archived_at'));
		return $this->findEntity($qb);
	}

	/** Also in the archive. Only for what concerns the families, not the event. */
	public function findAnywhere(int $id): Event {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return Event[] */
	public function findArchived(int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('archived_at'))
			->orderBy('start_date', 'DESC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @return Event[] */
	public function findAll(int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNull('archived_at'))
			->orderBy('start_date', 'DESC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByRemoteId(string $remoteId): ?Event {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('remote_id', $qb->createNamedParameter($remoteId)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Run $fn while no other request can change the places of this event.
	 * The update changes nothing but locks the row, so that two families
	 * registering at the same moment cannot both get the last place.
	 */
	public function locked(int $id, callable $fn): mixed {
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->update($this->getTableName())->set('id', 'id')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
			$result = $fn();
			$this->db->commit();
			return $result;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return Event[] */
	public function findSyncPending(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('sync_pending', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		return $this->findEntities($qb);
	}

	/** Send coming events to the website again: their bank account changed, or whether they need one. */
	public function markBankAccountsForSync(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('sync_pending', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('status', $qb->createNamedParameter('published')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->gte('start_date', $qb->createNamedParameter(date('Y-m-d'))),
				$qb->expr()->gte('end_date', $qb->createNamedParameter(date('Y-m-d')))
			));
		$qb->executeStatement();
	}

	/** @return Event[] published events that are not over */
	public function findPublishedFrom(string $today): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('published')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->gte('start_date', $qb->createNamedParameter($today)),
				$qb->expr()->gte('end_date', $qb->createNamedParameter($today)),
			));
		return $this->findEntities($qb);
	}

	/** @return Event[] events with their own confirmation email, whatever their status */
	public function findWithConfirmation(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('mail_confirmation'));
		return $this->findEntities($qb);
	}

	/** Push this event again with the next SyncRetryJob run, if the website has it. */
	public function markForSync(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('sync_pending', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('published')));
		$qb->executeStatement();
	}

	/** Push all published events again with the next SyncRetryJob run. */
	public function markPublishedForSync(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('sync_pending', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('status', $qb->createNamedParameter('published')));
		$qb->executeStatement();
	}

	/** Events at saved locations, also archived ones, newest first. @return array[] plain rows */
	public function findWithLocation(?int $locationId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'title', 'start_date', 'end_date', 'archived_at', 'location_id')->from($this->getTableName())
			->where($locationId === null ? $qb->expr()->isNotNull('location_id')
				: $qb->expr()->eq('location_id', $qb->createNamedParameter($locationId, IQueryBuilder::PARAM_INT)))
			->orderBy('start_date', 'DESC');
		$res = $qb->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		return $rows;
	}

	/** @return Event[] published events at this location that are not over */
	public function findPublishedAt(int $locationId, string $today): array {
		return array_values(array_filter($this->findPublishedFrom($today), static fn (Event $e) => $e->getLocationId() === $locationId && $e->getArchivedAt() === null));
	}

	public function moveLocation(int $from, ?int $to): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('location_id', $qb->createNamedParameter($to, $to === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('location_id', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
