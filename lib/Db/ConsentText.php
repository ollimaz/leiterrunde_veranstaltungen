<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * One wording of the consents, as families saw it. Never changed, never deleted.
 *
 * @method string getVersion()
 * @method void setVersion(string $v)
 * @method string getContent()
 * @method void setContent(string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class ConsentText extends BaseEntity {
	protected string $version = '';
	protected string $content = '';
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('createdAt', 'integer');
	}
}
