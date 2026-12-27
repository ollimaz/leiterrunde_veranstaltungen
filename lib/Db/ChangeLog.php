<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The change log of the core app keeps old and new values. When personal data
 * is erased, they have to go too. Who changed what, and when, stays.
 */
class ChangeLog {
	public function __construct(private IDBConnection $db) {
	}

	/** @param int[] $ids */
	public function forgetValues(string $entityType, array $ids): void {
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('lr_audit')
				->set('old_value', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->set('new_value', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->where($qb->expr()->eq('entity_type', $qb->createNamedParameter($entityType)))
				->andWhere($qb->expr()->in('entity_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}
}
