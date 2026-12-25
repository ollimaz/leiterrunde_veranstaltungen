<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;

/**
 * Global group-membership verification. A self-declared claim never grants
 * access by itself — it only creates a pending row until a human with the
 * presale.verify capability confirms it. Verified state has no expiry;
 * verifiers are reminded passively after the configured re-check interval.
 */
class MembershipService {
	public const MAX_GROUPS = 50;
	public const MAX_GROUP_LEN = 200;
	public const MAX_NUMBER_LEN = 50;

	public function __construct(
		private MembershipVerificationMapper $mapper,
		private ModuleConfigService $config,
		private AuditService $audit,
		private RegistrationApprovalService $approval,
	) {
	}

	/** @return string[] configured membership group names */
	public function groups(): array {
		$raw = $this->config->get('membership_groups', '');
		if ($raw === '') {
			return [];
		}
		$out = [];
		foreach (preg_split('/\r?\n/', $raw) as $line) {
			$line = trim((string)$line);
			if ($line !== '' && mb_strlen($line) <= self::MAX_GROUP_LEN) {
				$out[] = $line;
			}
		}
		return array_slice(array_values(array_unique($out)), 0, self::MAX_GROUPS);
	}

	public function recheckMonths(): int {
		return max(1, min(120, (int)$this->config->get('membership_recheck_months', '12')));
	}

	public static function validateGroupList(string $raw): void {
		$lines = array_values(array_filter(array_map(static fn ($l) => trim((string)$l), preg_split('/\r?\n/', $raw) ?: [])));
		if (count($lines) > self::MAX_GROUPS) {
			throw new ApiException('Too many membership groups (max ' . self::MAX_GROUPS . ')', 422);
		}
		foreach ($lines as $line) {
			if (mb_strlen($line) > self::MAX_GROUP_LEN) {
				throw new ApiException('Group name too long (max ' . self::MAX_GROUP_LEN . ' chars)', 422);
			}
		}
	}

	public function isValidGroup(string $group): bool {
		return in_array($group, $this->groups(), true);
	}

	public function isVerified(int $childId): bool {
		$row = $this->mapper->findForChild($childId);
		return $row !== null && $row->getStatus() === MembershipVerification::STATUS_VERIFIED;
	}

	/**
	 * Record a self-declared membership claim. Returns the resulting state:
	 * 'verified' (already verified), 'pending' (new or refreshed claim) or
	 * 'invalid_group' (rejected input — never stored).
	 */
	public function claim(int $childId, string $group, string $source = 'sync', ?int $now = null, ?string $number = null): string {
		$group = trim($group);
		if ($group === '' || mb_strlen($group) > self::MAX_GROUP_LEN || !$this->isValidGroup($group)) {
			return 'invalid_group';
		}
		$now ??= time();
		$row = $this->mapper->findForChild($childId);
		if ($row !== null && $row->getStatus() === MembershipVerification::STATUS_VERIFIED) {
			return 'verified';
		}
		$before = $row?->jsonSerialize();
		if ($row === null) {
			$row = new MembershipVerification();
			$row->setChildId($childId);
		}
		$row->setGroupName($group);
		$row->setMemberNumber($number === null || trim($number) === '' ? null : mb_substr(trim($number), 0, self::MAX_NUMBER_LEN));
		$row->setStatus(MembershipVerification::STATUS_PENDING);
		$row->setClaimSource(mb_substr($source, 0, 20));
		$row->setClaimedAt($now);
		$row->setRejectReason(null);
		$row = $row->getId() === null ? $this->mapper->insert($row) : $this->mapper->update($row);
		$this->log($row, $before);
		return 'pending';
	}

	/**
	 * Confirm a membership whose number was found on the own member list.
	 * A membership that a person has already confirmed stays as it is.
	 */
	public function verifyByList(int $childId, string $number, ?int $now = null): void {
		if ($this->isVerified($childId)) {
			return;
		}
		$now ??= time();
		$row = $this->mapper->findForChild($childId);
		if ($row === null) {
			$row = new MembershipVerification();
			$row->setChildId($childId);
		}
		$row->setGroupName(MembershipVerification::GROUP_OWN);
		$row->setMemberNumber(mb_substr(trim($number), 0, self::MAX_NUMBER_LEN));
		$row->setClaimSource('list');
		$row->setClaimedAt($now);
		if ($row->getId() === null) {
			$row = $this->mapper->insert($row);
		}
		$this->verify($row, MembershipVerification::VERIFIED_BY_LIST, $now);
	}

	/**
	 * End list-based memberships whose number has left the member list.
	 * @param callable(string): bool $stillListed
	 */
	public function revokeListed(callable $stillListed): int {
		$n = 0;
		foreach ($this->mapper->findVerifiedByList() as $row) {
			if (!$stillListed((string)$row->getMemberNumber())) {
				$this->revoke($row, MembershipVerification::VERIFIED_BY_LIST);
				$n++;
			}
		}
		return $n;
	}

	public function verify(MembershipVerification $row, string $actor, ?int $now = null): MembershipVerification {
		$now ??= time();
		$before = $row->jsonSerialize();
		$row->setStatus(MembershipVerification::STATUS_VERIFIED);
		$row->setVerifiedBy($actor);
		$row->setVerifiedAt($now);
		$row->setConfirmedAt($now);
		$row->setRejectedBy(null);
		$row->setRejectedAt(null);
		$row->setRejectReason(null);
		$row->setRevokedBy(null);
		$row->setRevokedAt(null);
		$row = $this->mapper->update($row);
		$this->log($row, $before);
		$this->approval->activatePendingForChildGlobal($row->getChildId());
		return $row;
	}

	/** @param ?string $reason goes to the family with the news that the membership was not confirmed */
	public function reject(MembershipVerification $row, string $actor, ?int $now = null, ?string $reason = null): MembershipVerification {
		if ($row->getStatus() !== MembershipVerification::STATUS_PENDING) {
			throw new ApiException('Only pending claims can be rejected', 422);
		}
		$before = $row->jsonSerialize();
		$reason = Reason::clean($reason);
		$row->setStatus(MembershipVerification::STATUS_REJECTED);
		$row->setRejectReason($reason);
		$row->setRejectedBy($actor);
		$row->setRejectedAt($now ?? time());
		$row = $this->mapper->update($row);
		$this->log($row, $before);
		$this->approval->membershipRejected($row->getChildId(), $reason);
		return $row;
	}

	/**
	 * Correct the member number. A membership from the member list stays tied to
	 * the list only if the new number is on it; otherwise $actor vouches for it,
	 * and the next import of the list does not end it.
	 */
	public function changeNumber(MembershipVerification $row, string $number, string $actor, bool $listed): MembershipVerification {
		$number = trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $number));
		if (mb_strlen($number) > self::MAX_NUMBER_LEN) {
			throw new ApiException('The member number is too long (max 50 characters)', 422);
		}
		$before = $row->jsonSerialize();
		$row->setMemberNumber($number === '' ? null : $number);
		if ($row->getStatus() === MembershipVerification::STATUS_VERIFIED && $row->getVerifiedBy() === MembershipVerification::VERIFIED_BY_LIST && !$listed) {
			$row->setVerifiedBy($actor);
		}
		$row = $this->mapper->update($row);
		$this->log($row, $before);
		return $row;
	}

	private function log(MembershipVerification $row, ?array $before): void {
		$this->audit->diff('membership_verification', $row->getId(), $before, Reason::withoutText($row->jsonSerialize()));
	}

	public function revoke(MembershipVerification $row, string $actor, ?int $now = null): MembershipVerification {
		if ($row->getStatus() !== MembershipVerification::STATUS_VERIFIED) {
			throw new ApiException('Only verified memberships can be revoked', 422);
		}
		$before = $row->jsonSerialize();
		$row->setStatus(MembershipVerification::STATUS_REVOKED);
		$row->setRevokedBy($actor);
		$row->setRevokedAt($now ?? time());
		$row = $this->mapper->update($row);
		$this->log($row, $before);
		return $row;
	}

	/** Confirm that a membership is still valid; resets the re-check interval. */
	public function confirm(MembershipVerification $row, string $actor, ?int $now = null): MembershipVerification {
		if ($row->getStatus() !== MembershipVerification::STATUS_VERIFIED) {
			throw new ApiException('Only verified memberships can be confirmed', 422);
		}
		$before = $row->jsonSerialize();
		$row->setConfirmedAt($now ?? time());
		$row = $this->mapper->update($row);
		$this->log($row, $before);
		return $row;
	}

	public function recheckDue(MembershipVerification $row, ?int $now = null): bool {
		if ($row->getStatus() !== MembershipVerification::STATUS_VERIFIED) {
			return false;
		}
		$base = $row->getConfirmedAt() ?? $row->getVerifiedAt() ?? $row->getClaimedAt();
		return $base + $this->recheckMonths() * 30 * 86400 <= ($now ?? time());
	}
}
