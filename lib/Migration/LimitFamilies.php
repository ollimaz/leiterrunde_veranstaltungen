<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * families.read is for admins only since 0.0.29. Saved roles would keep the old
 * default, so they are changed once. Whoever gives it to other roles later keeps that.
 */
class LimitFamilies implements IRepairStep {
	private const DONE = 'families_limited';

	public function __construct(private IAppConfig $appConfig) {
	}

	public function getName(): string {
		return 'Leiterrunde Events: limit the families to admins';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueString(Application::APP_ID, self::DONE, '') !== '') {
			return;
		}
		$saved = json_decode($this->appConfig->getValueString('leiterrunde', 'role_caps', ''), true);
		if (is_array($saved) && isset($saved['families.read'])) {
			$saved['families.read'] = ['admin'];
			$this->appConfig->setValueString('leiterrunde', 'role_caps', (string)json_encode($saved));
		}
		$this->appConfig->setValueString(Application::APP_ID, self::DONE, '1');
	}
}
