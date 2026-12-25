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
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ActivityController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private ActivityGuardService $activity,
		private IUserSession $userSession,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	/** Current flags: which source reached which stage, and whether it is shut. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			return ['flags' => $this->activity->overview()];
		});
	}

	/** The team re-opens a shut account (or clears a flag). */
	#[NoAdminRequired]
	public function clear(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			$channel = (string)$this->request->getParam('channel', '');
			$actor = (string)$this->request->getParam('actor', '');
			if ($channel === '' || $actor === '') {
				throw new ApiException('channel and actor required', 422);
			}
			$by = $this->userSession->getUser()?->getUID() ?? 'team';
			$this->activity->clear($channel, $actor, $by);
			return ['ok' => true];
		});
	}
}
