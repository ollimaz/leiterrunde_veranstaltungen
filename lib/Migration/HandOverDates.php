<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\Leiterrunde\Migration\ImportOldDates;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Server;

/**
 * The dates of the team have moved to the Leiterrunde app. It takes them over when it
 * is updated; this catches what was entered here between the two updates. The table
 * lr_termine stays as it is.
 */
class HandOverDates implements IRepairStep {
	public function getName(): string {
		return 'Leiterrunde Events: hand the dates over to the Leiterrunde app';
	}

	public function run(IOutput $output): void {
		if (class_exists(ImportOldDates::class)) {
			Server::get(ImportOldDates::class)->run($output);
		}
	}
}
