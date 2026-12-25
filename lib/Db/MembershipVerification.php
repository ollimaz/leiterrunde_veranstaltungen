<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method int getChildId()
 * @method void setChildId(int $v)
 * @method string getGroupName()
 * @method void setGroupName(string $v)
 * @method ?string getMemberNumber()
 * @method void setMemberNumber(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getClaimSource()
 * @method void setClaimSource(string $v)
 * @method int getClaimedAt()
 * @method void setClaimedAt(int $v)
 * @method ?string getVerifiedBy()
 * @method void setVerifiedBy(?string $v)
 * @method ?int getVerifiedAt()
 * @method void setVerifiedAt(?int $v)
 * @method ?int getConfirmedAt()
 * @method void setConfirmedAt(?int $v)
 * @method ?string getRejectedBy()
 * @method void setRejectedBy(?string $v)
 * @method ?int getRejectedAt()
 * @method void setRejectedAt(?int $v)
 * @method ?string getRejectReason()
 * @method void setRejectReason(?string $v)
 * @method ?string getRevokedBy()
 * @method void setRevokedBy(?string $v)
 * @method ?int getRevokedAt()
 * @method void setRevokedAt(?int $v)
 */
class MembershipVerification extends BaseEntity {
	/** group_name and verified_by of memberships confirmed by the own member list */
	public const GROUP_OWN = '@own';
	public const VERIFIED_BY_LIST = '@member-list';

	public const STATUS_PENDING = 'pending';
	public const STATUS_VERIFIED = 'verified';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_REVOKED = 'revoked';

	protected int $childId = 0;
	protected string $groupName = '';
	protected ?string $memberNumber = null;
	protected string $status = self::STATUS_PENDING;
	protected string $claimSource = 'sync';
	protected int $claimedAt = 0;
	protected ?string $verifiedBy = null;
	protected ?int $verifiedAt = null;
	protected ?int $confirmedAt = null;
	protected ?string $rejectedBy = null;
	protected ?int $rejectedAt = null;
	protected ?string $rejectReason = null;
	protected ?string $revokedBy = null;
	protected ?int $revokedAt = null;

	public function __construct() {
		foreach (['childId', 'claimedAt', 'verifiedAt', 'confirmedAt', 'rejectedAt', 'revokedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
