<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * Limit of one child on one day, instead of the daily limit of the event.
 *
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method int getRegistrationId()
 * @method void setRegistrationId(int $v)
 * @method string getDay()
 * @method void setDay(string $v)
 * @method ?int getAmount()
 * @method void setAmount(?int $v)
 */
class KioskLimit extends BaseEntity {
	protected int $eventId = 0;
	protected int $registrationId = 0;
	protected string $day = '';
	/** In cents; null: no limit on this day. */
	protected ?int $amount = null;

	public function __construct() {
		foreach (['eventId', 'registrationId', 'amount'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
