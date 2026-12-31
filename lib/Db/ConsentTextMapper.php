<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\IDBConnection;

/** @extends QBMapper<ConsentText> */
class ConsentTextMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'lr_consent_texts', ConsentText::class);
	}

	public function findVersion(string $version): ?ConsentText {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('version', $qb->createNamedParameter($version)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function remember(string $version, string $content, int $now): void {
		if ($this->findVersion($version) !== null) {
			return;
		}
		$t = new ConsentText();
		$t->setVersion($version);
		$t->setContent($content);
		$t->setCreatedAt($now);
		try {
			$this->insert($t);
		} catch (Exception $e) {
			// Two pushes at the same moment store the same wording.
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}
}
