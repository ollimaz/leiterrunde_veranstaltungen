<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * A place where events take place. Events keep their own text for the families
 * and point here with location_id.
 *
 * @method string getName()
 * @method void setName(string $v)
 * @method ?string getAddress()
 * @method void setAddress(?string $v)
 * @method ?float getLat()
 * @method void setLat(?float $v)
 * @method ?float getLon()
 * @method void setLon(?float $v)
 * @method ?string getNotes()
 * @method void setNotes(?string $v)
 * @method int getOnWebsite()
 * @method void setOnWebsite(int $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Location extends BaseEntity {
	protected string $name = '';
	protected ?string $address = null;
	protected ?float $lat = null;
	protected ?float $lon = null;
	/** Only for the team, never sent to the website. */
	protected ?string $notes = null;
	/** 1: the website shows the address and a map. */
	protected int $onWebsite = 1;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('lat', 'float');
		$this->addType('lon', 'float');
		foreach (['onWebsite', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
