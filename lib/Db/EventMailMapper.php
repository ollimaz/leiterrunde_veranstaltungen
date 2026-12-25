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

/** @extends QBMapper<EventMail> */
class EventMailMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_event_mails', EventMail::class);
	}

	public function find(int $id): EventMail {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	public function findByRequest(string $requestId): ?EventMail {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return EventMail[] newest first */
	public function findForEvent(int $eventId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return EventMail[] planned emails whose time has come */
	public function findDue(int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(EventMail::PLANNED)))
			->andWhere($qb->expr()->lte('send_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('send_at', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return EventMail[] started emails that later registrations get too */
	public function findAutoLater(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(EventMail::STARTED)))
			->andWhere($qb->expr()->eq('auto_later', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return bool false if another process or a click on "stop" was faster */
	public function changeStatus(int $id, string $from, string $to): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())->set('status', $qb->createNamedParameter($to))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($from)));
		return $qb->executeStatement() === 1;
	}

	/** @return int[] emails of events that ended before $date */
	public function idsOfEventsBefore(string $date): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.id')->from($this->getTableName(), 'm')
			->innerJoin('m', 'lr_events', 'e', 'm.event_id = e.id')
			->where($qb->expr()->lt('e.start_date', $qb->createNamedParameter($date)))
			->andWhere($qb->expr()->orX($qb->expr()->isNull('e.end_date'), $qb->expr()->lt('e.end_date', $qb->createNamedParameter($date))));
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}
}
