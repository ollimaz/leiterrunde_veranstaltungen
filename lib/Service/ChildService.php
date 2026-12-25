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
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;

/**
 * Children in the families view: correct, delete, move to another or a new
 * family. Membership and pre-sale access hang on the child and move along
 * unchanged; registrations keep their place, price and payment.
 */
class ChildService {
	public function __construct(
		private ChildMapper $children,
		private GuardianMapper $guardians,
		private RegistrationMapper $registrations,
		private PresaleAccessMapper $presaleAccess,
		private MembershipVerificationMapper $memberships,
		private EventMapper $events,
		private FamilyService $families,
		private AuditService $audit,
		private KioskService $kiosk,
	) {
	}

	public function add(int $guardianId, array $data, ?int $now = null): Child {
		$guardian = $this->guardians->find($guardianId);
		$new = new Child();
		$this->families->applyChildData($new, $data);
		$this->refuseDuplicate($new, $guardianId);
		return $this->families->addChild($guardian, $data, null, $now ?? time());
	}

	/** @param list<array> $children at least one */
	public function createFamily(array $guardian, array $children, bool $consent, ?int $now = null): Guardian {
		$now ??= time();
		$children = array_values(array_filter($children, 'is_array'));
		if ($children === []) {
			throw new ApiException('Please enter at least one child', 422);
		}
		FamilyService::checkContact($guardian);
		foreach ($children as $c) {
			$this->families->applyChildData(new Child(), $c); // nothing is stored if one of them is incomplete
		}
		$family = $this->families->newFamily($guardian, trim((string)$children[0]['last_name']), $consent, $now);
		foreach ($children as $c) {
			$this->families->addChild($family, $c, null, $now);
		}
		return $family;
	}

	public function update(int $id, string $firstName, string $lastName, string $birthdate, ?int $now = null): Child {
		$child = $this->children->find($id);
		$before = $child->jsonSerialize();
		$oldName = self::fullName($child);
		$this->families->applyChildData($child, ['first_name' => $firstName, 'last_name' => $lastName, 'birthdate' => $birthdate]);
		$this->refuseDuplicate($child, $child->getGuardianId());
		$child->setUpdatedAt($now ?? time());
		$child = $this->children->update($child);
		foreach ($this->registrations->findForChild($id) as $r) {
			// A name that somebody changed in the registration itself stays.
			if ($r->getName() === $oldName) {
				$r->setName(self::fullName($child));
				$this->registrations->update($r);
			}
		}
		$this->audit->diff('child', $id, $before, $child->jsonSerialize());
		return $child;
	}

	/** Past and cancelled registrations stay without personal data, like when a family is deleted. */
	public function delete(int $id, ?int $now = null): void {
		$child = $this->children->find($id);
		$regs = $this->registrations->findForChild($id);
		foreach ($regs as $r) {
			if ($r->getStatus() !== 'cancelled' && !$this->isOver($r, $now ?? time())) {
				throw new ApiException('The child is still registered for an event. Cancel the registration first.', 422);
			}
		}
		$this->kiosk->requirePaidOut($regs);
		foreach ($regs as $r) {
			$this->families->anonymizeRegistration($r);
		}
		$this->presaleAccess->deleteForChild($id);
		$this->memberships->deleteForChild($id);
		$this->children->delete($child);
		$this->audit->diff('child', $id, null, ['_action' => 'deleted']);
	}

	public function move(int $id, int $guardianId, ?int $now = null): Guardian {
		$child = $this->children->find($id);
		$target = $this->guardians->find($guardianId);
		if ($child->getGuardianId() === $guardianId) {
			throw new ApiException('The child already belongs to this family', 422);
		}
		$this->refuseDuplicate($child, $guardianId);
		$this->assign($child, $target, $now ?? time());
		return $target;
	}

	/**
	 * Split: the child gets a family of its own. The emergency contacts are
	 * copied, so that the child never ends up without one.
	 */
	public function split(int $id, array $guardian, bool $consent, ?int $now = null): Guardian {
		$now ??= time();
		$child = $this->children->find($id);
		$from = $this->guardians->find($child->getGuardianId());
		$target = $this->families->newFamily([
			'name' => $guardian['name'] ?? '',
			'email' => $guardian['email'] ?? '',
			'mobile' => $guardian['mobile'] ?? '',
			'emergency_contacts' => $from->emergencyContacts(),
		], $child->getLastName(), $consent, $now);
		$this->assign($child, $target, $now, $consent);
		return $target;
	}

	private function assign(Child $child, Guardian $target, int $now, ?bool $consented = null): void {
		$from = $child->getGuardianId();
		$regs = $this->registrations->findForChild($child->getId());
		$child->setGuardianId($target->getId());
		$child->setLinkState(Child::LINK_CONFIRMED);
		// Consent of the new family alone does not extend the data of a child stored without it.
		if ($target->getConsent() && ($consented ?? $this->guardians->find($from)->getConsent())) {
			$child->setPurgeAfter(max((int)$target->getPurgeAfter(), $this->families->computeChildPurge(true, null, $now)));
		} else {
			// Without consent only as long as the last event needs it.
			$ends = array_filter(array_map(fn (Registration $r) => $this->eventEnd($r), $regs));
			$child->setPurgeAfter($this->families->computeChildPurge(false, $ends === [] ? null : max([...$ends, date('Y-m-d', $now)]), $now));
		}
		$child->setUpdatedAt($now);
		$this->children->update($child);
		foreach ($regs as $r) {
			$r->setGuardianId($target->getId());
			$this->registrations->update($r);
		}
		if ($target->getConsent() && $child->getPurgeAfter() !== null && (int)$target->getPurgeAfter() < (int)$child->getPurgeAfter()) {
			$target->setPurgeAfter($child->getPurgeAfter());
			$target->setUpdatedAt($now);
			$this->guardians->update($target);
		}
		$this->audit->diff('child', $child->getId(), null, ['_action' => 'moved:' . $from . '>' . $target->getId()]);
	}

	private function refuseDuplicate(Child $child, int $guardianId): void {
		foreach ($this->children->findForGuardian($guardianId) as $other) {
			if ($other->getId() !== $child->getId() && $other->getNameNorm() === $child->getNameNorm() && $other->getBirthdate() === $child->getBirthdate()) {
				throw new ApiException('This family already has a child with this name and birthdate', 422);
			}
		}
	}

	private function eventEnd(Registration $r): ?string {
		try {
			$event = $this->events->find($r->getEventId());
		} catch (\Throwable) {
			return null;
		}
		return $event->getEndDate() ?? $event->getStartDate();
	}

	private function isOver(Registration $r, int $now): bool {
		$end = $this->eventEnd($r);
		return $end === null || $end < date('Y-m-d', $now);
	}

	private static function fullName(Child $c): string {
		return trim($c->getFirstName() . ' ' . $c->getLastName());
	}
}
