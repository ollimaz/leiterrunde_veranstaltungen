<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method string getLabel()
 * @method void setLabel(string $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method string getDueDate()
 * @method void setDueDate(string $v)
 * @method ?string getAmount()
 * @method void setAmount(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?string getNotes()
 * @method void setNotes(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class EventMilestone extends BaseEntity {
	protected int $eventId = 0;
	protected string $label = '';
	protected string $kind = 'deadline';
	protected string $dueDate = '';
	protected ?string $amount = null;
	protected string $status = 'open';
	protected ?string $notes = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['eventId', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
