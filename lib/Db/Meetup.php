<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * Something for families that takes place again and again, without registration.
 *
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method string getStartDate()
 * @method void setStartDate(string $v)
 * @method ?string getRepeatUntil()
 * @method void setRepeatUntil(?string $v)
 * @method string getFreq()
 * @method void setFreq(string $v)
 * @method ?string getStartTime()
 * @method void setStartTime(?string $v)
 * @method ?string getEndTime()
 * @method void setEndTime(?string $v)
 * @method ?string getBreaks()
 * @method void setBreaks(?string $v)
 * @method ?string getLocation()
 * @method void setLocation(?string $v)
 * @method ?int getLocationId()
 * @method void setLocationId(?int $v)
 * @method ?int getAgeMin()
 * @method void setAgeMin(?int $v)
 * @method ?int getAgeMax()
 * @method void setAgeMax(?int $v)
 * @method ?string getContact()
 * @method void setContact(?string $v)
 * @method int getOnWebsite()
 * @method void setOnWebsite(int $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Meetup extends BaseEntity {
	protected string $title = '';
	protected ?string $description = null;
	/** The first day. Weekday and day of the month follow from it, as in the calendar of the core app. */
	protected string $startDate = '';
	protected ?string $repeatUntil = null;
	protected string $freq = '';
	protected ?string $startTime = null;
	protected ?string $endTime = null;
	/** JSON [{from, to, note}]: days without the meetup, for example in the holidays. */
	protected ?string $breaks = null;
	protected ?string $location = null;
	protected ?int $locationId = null;
	protected ?int $ageMin = null;
	protected ?int $ageMax = null;
	/** Whom families can ask, shown on the website. */
	protected ?string $contact = null;
	protected int $onWebsite = 0;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['locationId', 'ageMin', 'ageMax', 'onWebsite', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** @return list<array{from: string, to: string, note: string}> */
	public function breakList(): array {
		$list = json_decode((string)$this->breaks, true);
		return is_array($list) ? $list : [];
	}
}
