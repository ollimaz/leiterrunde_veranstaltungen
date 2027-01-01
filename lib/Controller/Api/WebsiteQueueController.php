<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Diagnostic page: what waits for the website and what it confirmed. Never returns the secret or personal data. */
class WebsiteQueueController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventSyncService $sync,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			return $this->sync->diagnostics();
		});
	}

	#[NoAdminRequired]
	public function addresses(string $allowed = ''): JSONResponse {
		return $this->wrap(function () use ($allowed) {
			$this->perm->require('settings.manage');
			$this->sync->allowAddresses($allowed);
			return $this->sync->diagnostics();
		});
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function send(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			$this->sync->sendNow();
			return $this->sync->diagnostics();
		});
	}
}
