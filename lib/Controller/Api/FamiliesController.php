<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService;
use OCA\LeiterrundeVeranstaltungen\Service\AgeRange;
use OCA\LeiterrundeVeranstaltungen\Service\ChildService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyMergeService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\KioskService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class FamiliesController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private GuardianMapper $guardianMapper,
		private ChildMapper $childMapper,
		private RegistrationMapper $regMapper,
		private PresaleAccessMapper $presaleAccessMapper,
		private MembershipVerificationMapper $memberships,
		private AuditService $audit,
		private FamilyMergeService $merge,
		private KioskService $kiosk,
		private ChildService $childService,
		private ActivityGuardService $activity,
		private RegistrationAccessService $access,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('families.read');
			$out = [];
			$guardians = $this->guardianMapper->findAll();
			$byFamily = [];
			foreach ($guardians as $g) {
				$byFamily[$g->getId()] = $this->childMapper->findForGuardian($g->getId());
			}
			$doubles = FamilyMergeService::possibleDoubles($guardians, $byFamily);
			foreach ($guardians as $g) {
				$children = $byFamily[$g->getId()];
				$row = self::familyRow($g, $children);
				$row['children'] = array_map(self::childRow(...), $children);
				$row['possible_doubles'] = $doubles[$g->getId()] ?? [];
				$out[] = $row;
			}
			return $out;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('families.read');
			$this->activity->enterUserRead($id, 'family_view');
			$children = $this->childMapper->findForGuardian($id);
			$g = self::familyRow($this->guardianMapper->find($id), $children);
			$g['children'] = [];
			$memberships = [];
			if ($this->perm->has('presale.verify')) {
				foreach ($this->memberships->findForChildren(array_map(static fn ($c) => $c->getId(), $children)) as $childId => $m) {
					$memberships[$childId] = [
						'status' => $m->getStatus(),
						'group_name' => $m->getGroupName(),
						'member_number' => $m->getMemberNumber(),
					];
				}
			}
			$regs = array_map(fn (Child $c) => $this->regMapper->findForChild($c->getId()), $children);
			$byId = array_combine(array_map(static fn (Child $c) => $c->getId(), $children), $children);
			$doubles = RegistrationDetailsService::doubles(array_merge(...$regs), $byId);
			foreach ($children as $i => $c) {
				$row = self::childRow($c);
				$row['membership'] = $memberships[$c->getId()] ?? null;
				$row['registrations'] = array_map(
					fn ($r) => $this->access->seesDetails($r->getEventId())
						? $r->jsonSerialize() + ['double_of' => $doubles[$r->getId()] ?? []]
						: RegistrationAccessService::nameOnly($r),
					$regs[$i]
				);
				$g['children'][] = $row;
			}
			return $g;
		});
	}

	private static function childRow(Child $c): array {
		return $c->jsonSerialize() + ['age' => AgeRange::ageOn($c->getBirthdate(), date('Y-m-d'))];
	}

	/**
	 * Familien aus der Zeit vor dem Familiennamen haben noch keinen gespeichert:
	 * Anzeige dann nach dem Nachnamen des ersten Kindes, sonst nach dem Elternteil.
	 */
	private static function familyRow(Guardian $g, array $children): array {
		$row = $g->jsonSerialize();
		if (($row['family_name'] ?? '') === '') {
			$row['family_name'] = ($children === [] ? null : FamilyService::defaultFamilyName($children[0]->getLastName())) ?? $g->getName();
		}
		return $row;
	}

	/** A new family with its children, without a registration. */
	#[NoAdminRequired]
	public function create(array $guardian = [], array $children = [], bool $consent = false): JSONResponse {
		return $this->wrap(function () use ($guardian, $children, $consent) {
			$this->perm->require('families.write');
			return ['guardian_id' => $this->childService->createFamily($guardian, $children, $consent)->getId()];
		});
	}

	#[NoAdminRequired]
	public function addChild(int $id, string $first_name = '', string $last_name = '', string $birthdate = ''): JSONResponse {
		return $this->wrap(function () use ($id, $first_name, $last_name, $birthdate) {
			$this->perm->require('families.write');
			return self::childRow($this->childService->add($id, ['first_name' => $first_name, 'last_name' => $last_name, 'birthdate' => $birthdate]));
		});
	}

	/** The family from_id becomes part of this one. */
	#[NoAdminRequired]
	public function merge(int $id, int $from_id = 0): JSONResponse {
		return $this->wrap(function () use ($id, $from_id) {
			$this->perm->require('families.write');
			return ['guardian_id' => $this->merge->merge($from_id, $id)->getId()];
		});
	}

	#[NoAdminRequired]
	public function update(int $id, ?string $name = null, ?string $family_name = null, ?string $email = null, ?string $phone = null,
		?string $mobile = null, ?string $street = null, ?string $house_number = null,
		?string $zip = null, ?string $city = null, ?string $emergency_name = null,
		?string $emergency_phone = null, ?array $emergency_contacts = null): JSONResponse {
		return $this->wrap(function () use ($id, $name, $family_name, $email, $phone, $mobile, $street, $house_number, $zip, $city, $emergency_name, $emergency_phone, $emergency_contacts) {
			$this->perm->require('families.write');
			$g = $this->guardianMapper->find($id);
			$before = $g->jsonSerialize();
			$params = $this->request->getParams();
			$data = compact('name', 'family_name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city', 'emergency_name', 'emergency_phone');
			foreach (array_keys($data) as $k) {
				if (!array_key_exists($k, $params)) {
					unset($data[$k]);
				}
			}
			if (array_key_exists('name', $data) && ($data['name'] === null || trim((string)$data['name']) === '')) {
				throw new ApiException('Name ist erforderlich', 422);
			}
			foreach ($data as $k => $v) {
				$v = $v === null ? null : mb_substr(trim((string)$v), 0, $k === 'family_name' ? 255 : 320);
				$setter = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)));
				$g->$setter($v === '' ? null : $v);
			}
			if ($emergency_contacts !== null) {
				$g->applyEmergencyContacts(FamilyService::normalizeEmergencyContacts($emergency_contacts));
			}
			$g->setUpdatedAt(time());
			$g = $this->guardianMapper->update($g);
			$this->audit->diff('guardian', $g->getId(), $before, $g->jsonSerialize());
			return $g->jsonSerialize();
		});
	}

	/**
	 * DSGVO-Löschung: Guardian + Kinder + verknüpfte Registrierungs-PII
	 * anonymisieren. Zahlungsreferenzen/Obligationen bleiben bestehen.
	 */
	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('families.write');
			$g = $this->guardianMapper->find($id);
			$this->kiosk->requirePaidOut($this->regMapper->findForGuardian($id));
			foreach ($this->childMapper->findForGuardian($id) as $c) {
				$this->kiosk->requirePaidOut($this->regMapper->findForChild($c->getId()));
			}
			foreach ($this->childMapper->findForGuardian($id) as $c) {
				foreach ($this->regMapper->findForChild($c->getId()) as $r) {
					$this->anonymize($r);
				}
				$this->presaleAccessMapper->deleteForChild($c->getId());
				$this->memberships->deleteForChild($c->getId());
				$this->childMapper->delete($c);
				$this->audit->diff('child', $c->getId(), null, ['_action' => 'deleted']);
			}
			foreach ($this->regMapper->findForGuardian($id) as $r) {
				$this->anonymize($r);
			}
			$this->guardianMapper->delete($g);
			$this->audit->diff('guardian', $id, null, ['_action' => 'deleted']);
			return new JSONResponse(['ok' => true], Http::STATUS_OK);
		});
	}

	private function anonymize($r): void {
		$r->setName(FamilyService::ANONYMIZED_NAME);
		$r->setEmail(null);
		$r->setPhone(null);
		$r->setData('{}');
		$r->setCancelReason(null);
		$r->setMemberRejectReason(null);
		$r->setChildId(null);
		$r->setGuardianId(null);
		$r->setUpdatedAt(time());
		$this->regMapper->update($r);
	}
}
