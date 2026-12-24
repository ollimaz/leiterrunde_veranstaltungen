<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class MembershipsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private MembershipVerificationMapper $mapper,
		private ChildMapper $childMapper,
		private MembershipService $service,
		private EventSyncService $sync,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('presale.verify');
			$rows = $this->mapper->findAll();
			return [
				'groups' => $this->service->groups(),
				'recheck_months' => $this->service->recheckMonths(),
				'memberships' => array_map(fn ($row) => $this->serialize($row), $rows),
			];
		});
	}

	#[NoAdminRequired]
	public function verify(int $id): JSONResponse {
		return $this->mutate($id, fn ($row, $actor) => $this->service->verify($row, $actor));
	}

	#[NoAdminRequired]
	public function reject(int $id): JSONResponse {
		return $this->mutate($id, fn ($row, $actor) => $this->service->reject($row, $actor));
	}

	#[NoAdminRequired]
	public function confirm(int $id): JSONResponse {
		return $this->mutate($id, fn ($row, $actor) => $this->service->confirm($row, $actor));
	}

	#[NoAdminRequired]
	public function revoke(int $id): JSONResponse {
		return $this->mutate($id, fn ($row, $actor) => $this->service->revoke($row, $actor));
	}

	private function mutate(int $id, callable $fn): JSONResponse {
		return $this->wrap(function () use ($id, $fn) {
			$this->perm->require('presale.verify');
			$actor = $this->perm->requireLoggedIn()->getUID();
			$row = $this->mapper->find($id);
			$row = $fn($row, $actor);
			$this->sync->announceRegistrations(); // it may have confirmed registrations or changed prices
			return $this->serialize($row);
		});
	}

	private function serialize(MembershipVerification $row): array {
		$out = $row->jsonSerialize();
		$out['recheck_due'] = $this->service->recheckDue($row);
		try {
			$child = $this->childMapper->find($row->getChildId());
			$out['child_name'] = trim($child->getFirstName() . ' ' . $child->getLastName());
			$out['birthdate'] = $child->getBirthdate();
		} catch (\Throwable) {
			$out['child_name'] = null;
			$out['birthdate'] = null;
		}
		return $out;
	}
}
