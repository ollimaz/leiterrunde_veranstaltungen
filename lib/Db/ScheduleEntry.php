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
 * @method ?string getStartTime()
 * @method void setStartTime(?string $v)
 * @method ?string getEndTime()
 * @method void setEndTime(?string $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method ?string getLocation()
 * @method void setLocation(?string $v)
 * @method ?string getGroupName()
 * @method void setGroupName(?string $v)
 * @method ?string getPersonIds()
 * @method void setPersonIds(?string $v)
 * @method ?string getDuty()
 * @method void setDuty(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class ScheduleEntry extends BaseEntity {
	protected int $eventId = 0;
	protected string $day = '';
	protected ?string $startTime = null;
	protected ?string $endTime = null;
	protected string $title = '';
	protected ?string $description = null;
	protected ?string $location = null;
	protected ?string $groupName = null;
	protected ?string $personIds = null;
	protected ?string $duty = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['eventId', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** @return int[] */
	public function personIdList(): array {
		$ids = json_decode($this->personIds ?? '[]', true);
		return is_array($ids) ? array_map('intval', $ids) : [];
	}
}
