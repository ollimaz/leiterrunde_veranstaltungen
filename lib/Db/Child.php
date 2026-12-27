<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method int getGuardianId()
 * @method void setGuardianId(int $v)
 * @method string getFirstName()
 * @method void setFirstName(string $v)
 * @method string getLastName()
 * @method void setLastName(string $v)
 * @method string getBirthdate()
 * @method void setBirthdate(string $v)
 * @method string getNameNorm()
 * @method void setNameNorm(string $v)
 * @method string getLinkState()
 * @method void setLinkState(string $v)
 * @method ?int getPurgeAfter()
 * @method void setPurgeAfter(?int $v)
 * @method ?int getMembershipId()
 * @method void setMembershipId(?int $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Child extends BaseEntity {
	public const LINK_CONFIRMED = 'confirmed';
	public const LINK_PENDING = 'pending';

	protected int $guardianId = 0;
	protected string $firstName = '';
	protected string $lastName = '';
	protected string $birthdate = '';
	protected string $nameNorm = '';
	protected string $linkState = self::LINK_CONFIRMED;
	protected ?int $purgeAfter = null;
	/** Membership kept with another record of the same person; null: this record has its own or none. */
	protected ?int $membershipId = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['guardianId', 'purgeAfter', 'membershipId', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
