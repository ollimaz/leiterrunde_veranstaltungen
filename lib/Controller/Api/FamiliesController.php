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
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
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
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('families.read');
			$out = [];
			foreach ($this->guardianMapper->findAll() as $g) {
				$row = $g->jsonSerialize();
				$row['children'] = array_map(
					static fn ($c) => $c->jsonSerialize(),
					$this->childMapper->findForGuardian($g->getId())
				);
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
			$g = $this->guardianMapper->find($id)->jsonSerialize();
			$g['children'] = [];
			foreach ($this->childMapper->findForGuardian($id) as $c) {
				$row = $c->jsonSerialize();
				$row['registrations'] = array_map(
					static fn ($r) => $r->jsonSerialize(),
					$this->regMapper->findForChild($c->getId())
				);
				$g['children'][] = $row;
			}
			return $g;
		});
	}

	#[NoAdminRequired]
	public function update(int $id, ?string $name = null, ?string $email = null, ?string $phone = null,
		?string $mobile = null, ?string $street = null, ?string $house_number = null,
		?string $zip = null, ?string $city = null, ?string $emergency_name = null,
		?string $emergency_phone = null): JSONResponse {
		return $this->wrap(function () use ($id, $name, $email, $phone, $mobile, $street, $house_number, $zip, $city, $emergency_name, $emergency_phone) {
			$this->perm->require('families.write');
			$g = $this->guardianMapper->find($id);
			$before = $g->jsonSerialize();
			$params = $this->request->getParams();
			$data = compact('name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city', 'emergency_name', 'emergency_phone');
			foreach (array_keys($data) as $k) {
				if (!array_key_exists($k, $params)) {
					unset($data[$k]);
				}
			}
			if (array_key_exists('name', $data) && ($data['name'] === null || trim((string)$data['name']) === '')) {
				throw new ApiException('Name ist erforderlich', 422);
			}
			foreach ($data as $k => $v) {
				$v = $v === null ? null : mb_substr(trim((string)$v), 0, 320);
				$setter = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)));
				$g->$setter($v === '' ? null : $v);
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
			foreach ($this->childMapper->findForGuardian($id) as $c) {
				foreach ($this->regMapper->findForChild($c->getId()) as $r) {
					$this->anonymize($r);
				}
				$this->presaleAccessMapper->deleteForChild($c->getId());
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
		$r->setChildId(null);
		$r->setGuardianId(null);
		$r->setUpdatedAt(time());
		$this->regMapper->update($r);
	}
}
