<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\Leiterrunde\Exception\ApiException;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IConfig;

class ModuleConfigService {
	public function __construct(private IAppConfig $appConfig, private IConfig $systemConfig) {
	}

	public function get(string $key, string $default = ''): string {
		$v = $this->appConfig->getValueString(Application::APP_ID, $key, '');
		return $v === '' ? $default : $v;
	}

	public function set(string $key, string $value): void {
		$this->appConfig->setValueString(Application::APP_ID, $key, $value);
	}

	/** When Nextcloud last ran its background jobs; 0 if unknown. */
	public function lastCron(): int {
		try {
			return $this->appConfig->getValueInt('core', 'lastcron');
		} catch (AppConfigTypeConflictException) {
			return (int)$this->appConfig->getValueString('core', 'lastcron');
		}
	}

	public function setRemoteUrl(string $value): void {
		$value = trim($value);
		if ($value !== '') {
			$isHttp = str_starts_with($value, 'http://');
			if (!str_starts_with($value, 'https://') && !($isHttp && $this->systemConfig->getSystemValueBool('debug'))) {
				throw new ApiException('Remote URL must start with https://', 422);
			}
			if (filter_var($value, FILTER_VALIDATE_URL) === false) {
				throw new ApiException('Invalid remote URL', 422);
			}
		}
		$this->set('remote_url', $value);
	}

	public function all(): array {
		return [
			'remote_url' => $this->get('remote_url'),
			'default_reg_fields' => $this->get('default_reg_fields', '[]'),
			'family_retention_months' => $this->get('family_retention_months', '24'),
			'family_grace_days' => $this->get('family_grace_days', '90'),
			'membership_groups' => $this->get('membership_groups'),
			'membership_recheck_months' => $this->get('membership_recheck_months', '12'),
			'activity_guard' => $this->get('activity_guard', '1'),
			'activity_window_min' => $this->get('activity_window_min', '10'),
			'activity_web_watch' => $this->get('activity_web_watch', '40'),
			'activity_user_watch' => $this->get('activity_user_watch', '50'),
			'activity_user_slow' => $this->get('activity_user_slow', '100'),
			'activity_user_lock' => $this->get('activity_user_lock', '200'),
			'activity_delay_ms' => $this->get('activity_delay_ms', '800'),
		];
	}
}
