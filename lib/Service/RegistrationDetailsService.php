<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;

/**
 * Adds what is known about the person to a list of registrations. Everyone
 * who may read registrations sees the age; birthdate and family data need
 * families.read, the membership needs presale.verify.
 */
class RegistrationDetailsService {
	public function __construct(
		private PermissionService $perm,
		private ChildMapper $children,
		private GuardianMapper $guardians,
		private MembershipVerificationMapper $memberships,
	) {
	}

	/**
	 * @param Registration[] $registrations
	 * @param Event[] $events the events of these registrations
	 * @return list<array<string, mixed>>
	 */
	public function rows(array $registrations, array $events): array {
		$events = self::byKey($events, 'getId');
		$childIds = self::ids($registrations, 'getChildId');
		$children = self::byKey($this->children->findByIds($childIds), 'getId');
		$guardians = $this->perm->has('families.read')
			? self::byKey($this->guardians->findByIds(self::ids($registrations, 'getGuardianId')), 'getId') : null;
		$memberships = $this->perm->has('presale.verify')
			? self::byKey($this->memberships->findForChildren($childIds), 'getChildId') : null;

		$doubles = self::doubles($registrations, $children);
		$out = [];
		foreach ($registrations as $r) {
			$event = $events[$r->getEventId()] ?? null;
			$child = $children[$r->getChildId()] ?? null;
			$row = $r->jsonSerialize();
			$row['double_of'] = $doubles[$r->getId()] ?? [];
			$row['age'] = AgeRange::ageOn($child?->getBirthdate(), $event?->getStartDate());
			$row['age_warning'] = $event === null ? null : AgeRange::check($event, $row['age']);
			if ($guardians !== null) {
				$g = $guardians[$r->getGuardianId()] ?? null;
				$row['birthdate'] = $child?->getBirthdate();
				$row['guardian'] = $g === null ? null : [
					'name' => $g->getName(),
					'email' => $g->getEmail(),
					'phone' => $g->getPhone(),
					'mobile' => $g->getMobile(),
					'street' => trim($g->getStreet() . ' ' . $g->getHouseNumber()),
					'city' => trim($g->getZip() . ' ' . $g->getCity()),
					'emergency_contacts' => $g->emergencyContacts(),
				];
			}
			if ($memberships !== null) {
				$m = $memberships[$r->getChildId()] ?? null;
				$row['membership'] = $m === null ? null : [
					'status' => $m->getStatus(),
					'group_name' => $m->getGroupName(),
					'member_number' => $m->getMemberNumber(),
				];
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * The same child registered more than once for the same event, cancelled ones aside. Without a stored child, name and
	 * email address have to match.
	 * @param Registration[] $registrations
	 * @param array<int, Child> $children
	 * @return array<int, list<int>> registration → the others, oldest first
	 */
	public static function doubles(array $registrations, array $children): array {
		$groups = [];
		foreach ($registrations as $r) {
			if ($r->getStatus() === 'cancelled' || $r->getName() === FamilyService::ANONYMIZED_NAME) {
				continue;
			}
			$child = $children[$r->getChildId()] ?? null;
			$who = $child !== null
				? $child->getNameNorm() . '|' . $child->getBirthdate()
				: '@' . FamilyService::normalizeName($r->getName(), '') . '|' . mb_strtolower(trim((string)$r->getEmail()), 'UTF-8');
			$groups[$r->getEventId() . '|' . $who][] = $r->getId();
		}
		$out = [];
		foreach ($groups as $ids) {
			sort($ids);
			foreach (count($ids) > 1 ? $ids : [] as $id) {
				$out[$id] = array_values(array_diff($ids, [$id]));
			}
		}
		return $out;
	}

	private static function byKey(array $entities, string $getter): array {
		$out = [];
		foreach ($entities as $e) {
			$out[$e->$getter()] = $e;
		}
		return $out;
	}

	/** @return list<int> */
	private static function ids(array $registrations, string $getter): array {
		return array_values(array_unique(array_filter(array_map(static fn ($r) => $r->$getter(), $registrations))));
	}
}
