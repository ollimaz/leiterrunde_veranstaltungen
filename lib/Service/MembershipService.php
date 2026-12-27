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
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;

/**
 * Global group-membership verification. A self-declared claim never grants
 * access by itself — it only creates a pending row until a human with the
 * presale.verify capability confirms it. Verified state has no expiry;
 * verifiers are reminded passively after the configured re-check interval.
 *
 * One membership per person, also when the person is stored in several
 * families. Name and birthdate alone never pass a confirmed membership on:
 * the email address of the family or the member number has to match as well,
 * or a human has verified both records.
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
		private ChildMapper $children,
		private GuardianMapper $guardians,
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
		$row = $this->joinPerson($childId, $row, $group, $number);
		if ($row?->getStatus() === MembershipVerification::STATUS_VERIFIED) {
			return 'verified';
		}
		$before = $row?->jsonSerialize();
		if ($row === null) {
			$row = new MembershipVerification();
			$row->setChildId($childId);
		}
		$number = mb_substr(trim((string)$number), 0, self::MAX_NUMBER_LEN);
		// The number from an earlier registration still counts if this one names none.
		if ($number !== '' || $row->getGroupName() !== $group) {
			$row->setMemberNumber($number === '' ? null : $number);
		}
		$row->setGroupName($group);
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
		$row = $this->joinPerson($childId, $this->mapper->findForChild($childId), MembershipVerification::GROUP_OWN, $number);
		if ($row?->getStatus() === MembershipVerification::STATUS_VERIFIED) {
			return;
		}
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

	/** @return int[] all records of the person this membership counts for */
	private function childIds(MembershipVerification $row): array {
		return array_values(array_unique([$row->getChildId(), ...($row->getId() === null ? [] : $this->mapper->linkedChildren($row->getId()))]));
	}

	private static function personKey(Child $c): string {
		return $c->getNameNorm() . '|' . $c->getBirthdate();
	}

	/**
	 * What identifies a person besides name and birthdate.
	 * @param int[] $childIds
	 * @return string[]
	 */
	private function marks(array $childIds, string $group, ?string $number): array {
		$norm = MemberListService::normalizeNumber((string)$number);
		$marks = $norm === '' ? [] : ['number|' . $group . '|' . $norm];
		$guardianIds = array_values(array_unique(array_map(static fn (Child $c) => $c->getGuardianId(), $this->children->findByIds($childIds))));
		foreach ($this->guardians->findByIds($guardianIds) as $g) {
			$email = mb_strtolower(trim((string)$g->getEmail()), 'UTF-8');
			if ($email !== '') {
				$marks[] = 'mail|' . $email;
			}
		}
		return $marks;
	}

	private function certain(MembershipVerification $a, MembershipVerification $b): bool {
		return array_intersect(
			$this->marks($this->childIds($a), $a->getGroupName(), $a->getMemberNumber()),
			$this->marks($this->childIds($b), $b->getGroupName(), $b->getMemberNumber()),
		) !== [];
	}

	/** @return MembershipVerification[] memberships of other records with the same name and birthdate */
	private function namesakes(int $childId, ?MembershipVerification $own): array {
		$child = $this->children->findByIds([$childId])[0] ?? null;
		if ($child === null || $child->getNameNorm() === '' || $child->getBirthdate() === '') {
			return [];
		}
		$ids = array_map(static fn (Child $c) => $c->getId(), $this->children->findByLookup($child->getNameNorm(), $child->getBirthdate()));
		$out = [];
		foreach ($this->mapper->findForChildren(array_values(array_diff($ids, [$childId]))) as $row) {
			if ($row->getId() !== $own?->getId()) {
				$out[$row->getId()] = $row;
			}
		}
		ksort($out);
		return $out;
	}

	/**
	 * The person registers again from another record: use the membership that
	 * is already there instead of asking the team a second time. A decision of
	 * the team against this very record stays until the team decides again.
	 */
	private function joinPerson(int $childId, ?MembershipVerification $own, string $group, ?string $number): ?MembershipVerification {
		if ($own !== null && $own->getStatus() !== MembershipVerification::STATUS_PENDING) {
			return $own;
		}
		$rank = static fn (MembershipVerification $m): int => match ($m->getStatus()) {
			MembershipVerification::STATUS_VERIFIED => 2, MembershipVerification::STATUS_PENDING => 1, default => 0,
		};
		$marks = $this->marks([$childId], $group, $number);
		$found = null;
		foreach ($this->namesakes($childId, $own) as $row) {
			if (($own !== null && $rank($row) === 0) || ($found !== null && $rank($row) <= $rank($found))) {
				continue;
			}
			if (array_intersect($marks, $this->marks($this->childIds($row), $row->getGroupName(), $row->getMemberNumber())) !== []) {
				$found = $row;
			}
		}
		if ($found === null) {
			return $own;
		}
		$joined = [$childId];
		if ($own === null) {
			$this->mapper->share($found, $childId);
			$this->audit->diff('membership_verification', $found->getId(), null, ['_action' => 'shared:' . $childId]);
		} else {
			$joined = $this->childIds($own);
			$this->absorb($own, $found);
		}
		if ($rank($found) === 2) {
			foreach ($joined as $id) {
				$this->approval->activatePendingForChildGlobal($id);
			}
		}
		return $found;
	}

	private function absorb(MembershipVerification $from, MembershipVerification $into): void {
		$before = $into->jsonSerialize();
		if ((string)$into->getMemberNumber() === '' && $from->getGroupName() === $into->getGroupName()) {
			$into->setMemberNumber($from->getMemberNumber());
		}
		if ($from->getStatus() === MembershipVerification::STATUS_VERIFIED) {
			$into->setConfirmedAt(max((int)$into->getConfirmedAt(), (int)$from->getConfirmedAt()) ?: null);
		}
		if ($into->jsonSerialize() !== $before) {
			$this->mapper->update($into);
			$this->log($into, $before);
		}
		$gone = Reason::withoutText($from->jsonSerialize());
		$this->mapper->absorb($from, $into);
		$this->audit->diff('membership_verification', $into->getId(), null, ['merged_records' => $gone]);
	}

	/** Of two confirmed memberships the one a human confirmed stays, then the one with a number, then the older one. */
	private static function better(MembershipVerification $a, MembershipVerification $b): MembershipVerification {
		$rank = static fn (MembershipVerification $m): array => [
			$m->getVerifiedBy() !== MembershipVerification::VERIFIED_BY_LIST, (string)$m->getMemberNumber() !== '', -(int)$m->getId(),
		];
		return $rank($b) > $rank($a) ? $b : $a;
	}

	/**
	 * Merge what belongs to the same person: confirmed memberships always,
	 * claims only if they certainly come from the same person.
	 * @param MembershipVerification[] $rows same name and birthdate
	 * @return array{rows: MembershipVerification[], confirmed: int[], merged: int} confirmed: children whose claim is settled by this
	 */
	private function unify(array $rows): array {
		$kept = null;
		$confirmed = [];
		$merged = 0;
		foreach ($rows as $row) {
			if ($row->getStatus() !== MembershipVerification::STATUS_VERIFIED) {
				continue;
			}
			if ($kept !== null) {
				$best = self::better($kept, $row);
				$this->absorb($best === $kept ? $row : $kept, $best);
				$merged++;
				$row = $best;
			}
			$kept = $row;
		}
		$out = $kept === null ? [] : [$kept];
		foreach ($rows as $row) {
			if ($row->getStatus() !== MembershipVerification::STATUS_PENDING) {
				continue;
			}
			foreach ($out as $into) {
				if ($this->certain($row, $into)) {
					if ($into === $kept) {
						array_push($confirmed, ...$this->childIds($row));
					}
					$this->absorb($row, $into);
					$merged++;
					continue 2;
				}
			}
			$out[] = $row;
		}
		return ['rows' => $out, 'confirmed' => $confirmed, 'merged' => $merged];
	}

	/**
	 * Merge memberships that were stored more than once per person.
	 * @return array{merged: int, confirmed: int[], failed: list<string>} confirmed: children that now have a confirmed membership; their
	 *                                              registrations still have to be confirmed
	 */
	public function mergeDoubles(): array {
		$rows = [];
		foreach ($this->mapper->findOpen() as $row) {
			$rows[$row->getChildId()] = $row;
		}
		$groups = [];
		foreach ($this->children->findByIds(array_keys($rows)) as $c) {
			if ($c->getNameNorm() !== '' && $c->getBirthdate() !== '') {
				$groups[self::personKey($c)][$rows[$c->getId()]->getId()] = $rows[$c->getId()];
			}
		}
		$out = ['merged' => 0, 'confirmed' => [], 'failed' => []];
		foreach ($groups as $group) {
			if (count($group) < 2) {
				continue;
			}
			ksort($group);
			try {
				$result = $this->unify($group);
			} catch (\Throwable $e) {
				// The other persons must not wait for this one.
				$out['failed'][] = $e::class;
				continue;
			}
			$out['merged'] += $result['merged'];
			array_push($out['confirmed'], ...$result['confirmed']);
		}
		return $out;
	}

	/**
	 * Open entries that name the same person as another one, but not certainly:
	 * a hint for whoever decides.
	 * @param MembershipVerification[] $rows
	 * @param array<int, Child> $children by id
	 * @return array<int, true> by membership
	 */
	public static function possibleDoubles(array $rows, array $children): array {
		$groups = [];
		foreach ($rows as $row) {
			$c = $children[$row->getChildId()] ?? null;
			if ($c !== null && in_array($row->getStatus(), [MembershipVerification::STATUS_PENDING, MembershipVerification::STATUS_VERIFIED], true)) {
				$groups[self::personKey($c)][] = $row->getId();
			}
		}
		$groups = array_filter($groups, static fn (array $ids) => count($ids) > 1);
		return array_fill_keys(array_merge([], ...array_values($groups)), true);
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
		$others = array_filter($this->namesakes($row->getChildId(), $row), static fn (MembershipVerification $m) => $m->getStatus() !== MembershipVerification::STATUS_REJECTED
			&& $m->getStatus() !== MembershipVerification::STATUS_REVOKED);
		$row = $this->unify([$row, ...$others])['rows'][0];
		foreach ($this->childIds($row) as $childId) {
			$this->approval->activatePendingForChildGlobal($childId);
		}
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
		foreach ($this->childIds($row) as $childId) {
			$this->approval->membershipRejected($childId, $reason);
		}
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
