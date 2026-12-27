<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;

/**
 * Adds what is known about the person to a list of registrations. Whoever is
 * not in the team of the event only gets the names, see RegistrationAccessService.
 */
class RegistrationDetailsService {
	public function __construct(
		private RegistrationAccessService $access,
		private ChildMapper $children,
		private GuardianMapper $guardians,
		private MembershipVerificationMapper $memberships,
		private RegistrationApprovalService $approval,
		private AttendanceMapper $attendance,
	) {
	}

	/**
	 * @param Registration[] $registrations
	 * @param Event[] $events the events of these registrations
	 * @return list<array<string, mixed>>
	 */
	public function rows(array $registrations, array $events): array {
		$events = self::byKey($events, 'getId');
		$names = [];
		$full = [];
		foreach ($registrations as $r) {
			if ($this->access->seesDetails($r->getEventId())) {
				$full[] = $r;
			} elseif ($r->getStatus() !== 'cancelled') {
				$names[] = RegistrationAccessService::nameOnly($r);
			}
		}
		$registrations = $full;
		$childIds = self::ids($registrations, 'getChildId');
		$children = self::byKey($this->children->findByIds($childIds), 'getId');
		$guardians = self::byKey($this->guardians->findByIds(self::ids($registrations, 'getGuardianId')), 'getId');
		$memberships = $this->memberships->findForChildren($childIds);

		$visits = $this->attendance->findForChildren($childIds);

		$doubles = self::doubles($registrations, $children);
		$out = $names;
		foreach ($registrations as $r) {
			$event = $events[$r->getEventId()] ?? null;
			$child = $children[$r->getChildId()] ?? null;
			$row = $r->jsonSerialize();
			$row['double_of'] = $doubles[$r->getId()] ?? [];
			$row['visits'] = count($visits[$r->getChildId()] ?? []);
			$row['age'] = AgeRange::ageOn($child?->getBirthdate(), $event?->getStartDate());
			$row['age_warning'] = $event === null ? null : AgeRange::check($event, $row['age']);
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
			$m = $memberships[$r->getChildId()] ?? null;
			$row['membership'] = $m === null ? null : [
				'id' => $m->getId(),
				'status' => $m->getStatus(),
				'group_name' => $m->getGroupName(),
				'member_number' => $m->getMemberNumber(),
			];
			// Confirming this one now would pass over the members.
			$row['presale_held'] = $event !== null && $r->getStatus() !== 'active' && $this->approval->heldByPresale($event, $r->getChildId());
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
