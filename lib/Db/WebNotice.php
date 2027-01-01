<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getEventId()
 * @method void setEventId(?int $v)
 * @method ?string getDeletedReg()
 * @method void setDeletedReg(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class WebNotice extends Entity {
	/** Event whose places or flyer changed; null if that is not known */
	protected ?int $eventId = null;
	/** The website's id of a registration that is gone */
	protected ?string $deletedReg = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('eventId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
