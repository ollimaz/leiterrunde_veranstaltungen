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

/** @extends QBMapper<EventMailRecipient> */
class EventMailRecipientMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_event_mail_rcpt', EventMailRecipient::class);
	}

	/** @return EventMailRecipient[] */
	public function findForMail(int $mailId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return array<int, EventMailRecipient> next message to send: one row per family */
	public function findQueued(int $now, ?int $mailId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(EventMailRecipient::QUEUED)))
			->andWhere($qb->expr()->lte('next_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		if ($mailId !== null) {
			$qb->andWhere($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Reserve all queued rows of a family in one step. Only one process gets them.
	 * @return EventMailRecipient[] empty if another process was faster
	 */
	public function claim(int $mailId, string $hash, int $now): array {
		// The token tells apart rows claimed by two processes at the same time.
		$token = substr(bin2hex(random_bytes(16)), 0, 32);
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(EventMailRecipient::SENDING))
			->set('error', $qb->createNamedParameter($token))
			->set('changed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('address_hash', $qb->createNamedParameter($hash)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(EventMailRecipient::QUEUED)));
		if ($qb->executeStatement() === 0) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('error', $qb->createNamedParameter($token)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * A process died while sending. Nobody knows whether the message went out,
	 * so it is not repeated; the team decides.
	 */
	public function failStale(int $before, int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(EventMailRecipient::FAILED))
			->set('error', $qb->createNamedParameter('unclear'))
			->set('changed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('status', $qb->createNamedParameter(EventMailRecipient::SENDING)))
			->andWhere($qb->expr()->lt('changed_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function skipQueued(int $mailId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())->set('status', $qb->createNamedParameter(EventMailRecipient::SKIPPED))
			->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(EventMailRecipient::QUEUED)));
		$qb->executeStatement();
	}

	/** @param int[] $mailIds */
	public function forgetAddresses(array $mailIds): void {
		foreach (array_chunk($mailIds, 500) as $ids) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($this->getTableName())->set('address_hash', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->where($qb->expr()->in('mail_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNotNull('address_hash'))
				->andWhere($qb->expr()->notIn('status', $qb->createNamedParameter([EventMailRecipient::QUEUED, EventMailRecipient::SENDING], IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	public function deleteForMail(int $mailId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
