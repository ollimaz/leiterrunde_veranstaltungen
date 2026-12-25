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
 * @method string getName()
 * @method void setName(string $v)
 * @method int getPrice()
 * @method void setPrice(int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method ?string getPicture()
 * @method void setPicture(?string $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 */
class KioskProduct extends BaseEntity {
	protected int $eventId = 0;
	protected string $name = '';
	/** In cents. */
	protected int $price = 0;
	/** 0: not for sale at the moment. */
	protected int $active = 1;
	protected int $position = 0;
	/** An emoji, a small photo as a data URL, or nothing. */
	protected ?string $picture = null;

	public function __construct() {
		foreach (['eventId', 'price', 'active', 'position'] as $p) {
			$this->addType($p, 'integer');
		}
		$this->addType('picture', 'string');
	}

	public function hasPhoto(): bool {
		return str_starts_with((string)$this->picture, 'data:');
	}

	/** Stands for the photo where the photo itself would be too much. Another photo has another key. */
	public function photoKey(): string {
		return substr(hash('sha256', (string)$this->picture), 0, 16);
	}
}
