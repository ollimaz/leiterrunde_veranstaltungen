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
 * @method string getDay()
 * @method void setDay(string $v)
 * @method string getDuty()
 * @method void setDuty(string $v)
 * @method int getPersonId()
 * @method void setPersonId(int $v)
 */
class EventDuty extends BaseEntity {
	protected int $eventId = 0;
	protected string $day = '';
	protected string $duty = '';
	protected int $personId = 0;

	public function __construct() {
		$this->addType('eventId', 'integer');
		$this->addType('personId', 'integer');
	}
}
