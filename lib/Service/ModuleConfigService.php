<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\Leiterrunde\Exception\ApiException;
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
		];
	}
}
