<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class SettingsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private ModuleConfigService $config,
		private SettingsService $coreSettings,
		private \OCA\LeiterrundeVeranstaltungen\Db\EventMapper $eventMapper,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			return array_merge($this->config->all(), [
				'shared_secret' => $this->coreSettings->get('shared_secret'),
			]);
		});
	}

	#[NoAdminRequired]
	public function update(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			foreach ($this->request->getParams() as $k => $v) {
				if (str_starts_with((string)$k, "_")) { continue; }
				if ($k === 'remote_url') {
					$this->config->setRemoteUrl((string)$v);
				} elseif ($k === 'default_reg_fields') {
					$this->coreSettings->validateRegFields((string)$v);
					$this->config->set('default_reg_fields', (string)$v);
				} elseif (in_array($k, ['family_retention_months', 'family_grace_days'], true)) {
					if (!is_numeric($v) || (int)$v < 0 || (int)$v > 1200) {
						throw new ApiException('Invalid value for setting: ' . $k, 422);
					}
					$this->config->set($k, (string)(int)$v);
				} elseif ($k === 'membership_groups') {
					\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::validateGroupList((string)$v);
					if ($this->config->get($k) !== (string)$v) {
						$this->config->set($k, (string)$v);
						$this->eventMapper->markPublishedForSync();
					}
				} elseif ($k === 'membership_recheck_months') {
					if (!is_numeric($v) || (int)$v < 1 || (int)$v > 120) {
						throw new ApiException('Invalid value for setting: ' . $k, 422);
					}
					$this->config->set($k, (string)(int)$v);
				} elseif (in_array($k, ['activity_window_min', 'activity_web_watch', 'activity_user_watch', 'activity_user_slow', 'activity_user_lock', 'activity_delay_ms'], true)) {
					if (!is_numeric($v) || (int)$v < 0 || (int)$v > 100000) {
						throw new ApiException('Invalid value for setting: ' . $k, 422);
					}
					$this->config->set($k, (string)(int)$v);
				} elseif ($k === 'activity_guard') {
					$this->config->set($k, ((string)$v === '0' || $v === '' || $v === false) ? '0' : '1');
				} else {
					throw new ApiException('Unbekannte Einstellung: ' . $k, 400);
				}
			}
			return $this->config->all();
		});
	}

	#[NoAdminRequired]
	public function regenerateSecret(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			return ['shared_secret' => $this->coreSettings->regenerateSharedSecret()];
		});
	}
}
