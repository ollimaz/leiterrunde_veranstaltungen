<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyMergeService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Once, with the update that stops storing families twice. Never again later:
 * families that the team separates on purpose may share email and address.
 */
class MergeDoubleFamilies implements IRepairStep {
	private const DONE = 'double_families_merged';

	public function __construct(
		private IAppConfig $appConfig,
		private FamilyMergeService $merge,
	) {
	}

	public function getName(): string {
		return 'Leiterrunde Events: merge families that were stored twice';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueString(Application::APP_ID, self::DONE, '') !== '') {
			return;
		}
		$result = $this->merge->mergeCertain();
		$this->appConfig->setValueString(Application::APP_ID, self::DONE, (string)time());
		$output->info($result['merged'] . ' families merged, ' . $result['skipped'] . ' left for the team');
	}
}
