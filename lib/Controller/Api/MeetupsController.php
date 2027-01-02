<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\MeetupService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Regular meetups: whoever sees events sees them, whoever plans events changes them. */
class MeetupsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private MeetupService $meetups,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return $this->meetups->overview(date('Y-m-d'));
		});
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->wrap(fn () => $this->save(null));
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->wrap(fn () => $this->save($id));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$this->meetups->delete($id);
			$this->audit->diff('meetup', $id, null, ['_action' => 'deleted']);
			$this->meetups->pushIfNeeded(date('Y-m-d'));
			return $this->meetups->overview(date('Y-m-d'));
		});
	}

	private function save(?int $id): array {
		$this->perm->require('events.write');
		[$before, $meetup] = $this->meetups->save($id, $this->request->getParams());
		$this->audit->diff('meetup', $meetup->getId(), $before, $meetup->jsonSerialize());
		$this->meetups->pushIfNeeded(date('Y-m-d'));
		return $this->meetups->overview(date('Y-m-d'));
	}
}
