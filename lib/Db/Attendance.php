<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * "Was there": all that stays of a participant or team member when an event is
 * archived. Belongs either to a stored child or to a person of the core app.
 *
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method string getStartDate()
 * @method void setStartDate(string $v)
 * @method ?int getChildId()
 * @method void setChildId(?int $v)
 * @method ?int getPersonId()
 * @method void setPersonId(?int $v)
 * @method ?string getRole()
 * @method void setRole(?string $v)
 */
class Attendance extends BaseEntity {
	protected int $eventId = 0;
	protected string $title = '';
	protected string $startDate = '';
	protected ?int $childId = null;
	protected ?int $personId = null;
	protected ?string $role = null;

	public function __construct() {
		foreach (['eventId', 'childId', 'personId'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** What the badges and the list of visits need. */
	public function visit(): array {
		return ['event_id' => $this->eventId, 'title' => $this->title, 'start_date' => $this->startDate, 'role' => $this->role];
	}
}
