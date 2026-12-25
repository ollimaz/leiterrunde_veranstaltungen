<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method string getName()
 * @method void setName(string $v)
 * @method string getSubject()
 * @method void setSubject(string $v)
 * @method string getBody()
 * @method void setBody(string $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class MailTemplate extends BaseEntity {
	protected string $name = '';
	protected string $subject = '';
	protected string $body = '';
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('updatedAt', 'integer');
	}
}
