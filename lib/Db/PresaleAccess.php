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
 * @method int getChildId()
 * @method void setChildId(int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method int getExpiresAt()
 * @method void setExpiresAt(int $v)
 * @method string getGrantedBy()
 * @method void setGrantedBy(string $v)
 * @method int getGrantedAt()
 * @method void setGrantedAt(int $v)
 * @method ?string getRevokedBy()
 * @method void setRevokedBy(?string $v)
 * @method ?int getRevokedAt()
 * @method void setRevokedAt(?int $v)
 */
class PresaleAccess extends BaseEntity {
	public const STATUS_ACTIVE = 'active';
	public const STATUS_REVOKED = 'revoked';

	protected int $eventId = 0;
	protected int $childId = 0;
	protected string $status = self::STATUS_ACTIVE;
	protected int $expiresAt = 0;
	protected string $grantedBy = '';
	protected int $grantedAt = 0;
	protected ?string $revokedBy = null;
	protected ?int $revokedAt = null;

	public function __construct() {
		foreach (['eventId', 'childId', 'expiresAt', 'grantedAt', 'revokedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
