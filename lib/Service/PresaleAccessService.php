<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;

class PresaleAccessService {
	private const MAX_VALID_DAYS = 3650;

	public function __construct(
		private PresaleAccessMapper $accessMapper,
		private EventMapper $eventMapper,
		private ChildMapper $childMapper,
		private GuardianMapper $guardianMapper,
		private AuditService $audit,
		private RegistrationApprovalService $approval,
	) {
	}

	public function grant(int $eventId, int $childId, ?int $expiresAt, string $actor, ?int $now = null): PresaleAccess {
		$now ??= time();
		$event = $this->eventMapper->find($eventId);
		$child = $this->childMapper->find($childId);
		try {
			$guardian = $this->guardianMapper->find($child->getGuardianId());
		} catch (\Throwable) {
			throw new ApiException('Only confirmed attendees can be verified', 422);
		}
		if ($child->getLinkState() !== Child::LINK_CONFIRMED || !$guardian->getConsent()
			|| ($child->getPurgeAfter() !== null && $child->getPurgeAfter() <= $now)) {
			throw new ApiException('Only confirmed attendees can be verified', 422);
		}
		$expiresAt ??= $now + max(1, $event->getVerificationValidDays()) * 86400;
		if ($expiresAt <= $now || $expiresAt > $now + self::MAX_VALID_DAYS * 86400) {
			throw new ApiException('Invalid verification expiry', 422);
		}

		$row = $this->accessMapper->findPair($eventId, $childId);
		$before = $row?->jsonSerialize();
		if ($row === null) {
			$row = new PresaleAccess();
			$row->setEventId($eventId);
			$row->setChildId($childId);
		}
		$row->setStatus(PresaleAccess::STATUS_ACTIVE);
		$row->setExpiresAt($expiresAt);
		$row->setGrantedBy($actor);
		$row->setGrantedAt($now);
		$row->setRevokedBy(null);
		$row->setRevokedAt(null);
		$row = $row->getId() === null ? $this->accessMapper->insert($row) : $this->accessMapper->update($row);
		$this->audit->diff('presale_access', $row->getId(), $before, $row->jsonSerialize());
		$this->approval->activatePendingForChild($event, $childId);
		return $row;
	}

	public function revoke(PresaleAccess $row, string $actor, ?int $now = null): PresaleAccess {
		if ($row->getStatus() !== PresaleAccess::STATUS_REVOKED) {
			$before = $row->jsonSerialize();
			$row->setStatus(PresaleAccess::STATUS_REVOKED);
			$row->setRevokedBy($actor);
			$row->setRevokedAt($now ?? time());
			$row = $this->accessMapper->update($row);
			$this->audit->diff('presale_access', $row->getId(), $before, $row->jsonSerialize());
		}
		return $row;
	}

	public function effectiveState(PresaleAccess $row, ?int $now = null): string {
		if ($row->getStatus() === PresaleAccess::STATUS_REVOKED) {
			return 'revoked';
		}
		return $row->getExpiresAt() > ($now ?? time()) ? 'active' : 'expired';
	}
}
