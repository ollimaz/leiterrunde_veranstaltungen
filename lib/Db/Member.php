<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * One entry of the association's own member list.
 *
 * @method string getMemberNumber()
 * @method void setMemberNumber(string $v)
 * @method string getNumberNorm()
 * @method void setNumberNorm(string $v)
 * @method string getFirstName()
 * @method void setFirstName(string $v)
 * @method string getLastName()
 * @method void setLastName(string $v)
 * @method ?string getBirthdate()
 * @method void setBirthdate(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class Member extends BaseEntity {
	protected string $memberNumber = '';
	protected string $numberNorm = '';
	protected string $firstName = '';
	protected string $lastName = '';
	protected ?string $birthdate = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		$out = parent::jsonSerialize();
		unset($out['number_norm']);
		return $out;
	}
}
