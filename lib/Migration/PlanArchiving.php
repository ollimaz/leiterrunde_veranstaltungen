<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * New events get a date for archiving by themselves. The ones from before get it
 * here, only once: whoever removes the date of an event keeps it that way.
 */
class PlanArchiving implements IRepairStep {
	private const DONE = 'archiving_planned';

	public function __construct(
		private IAppConfig $appConfig,
		private EventArchiveService $archive,
	) {
	}

	public function getName(): string {
		return 'Leiterrunde Events: plan the archiving of existing events';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueString(Application::APP_ID, self::DONE, '') !== '') {
			return;
		}
		$n = $this->archive->planExisting(date('Y-m-d'));
		$this->appConfig->setValueString(Application::APP_ID, self::DONE, '1');
		$output->info($n . ' events got a date for archiving');
	}
}
