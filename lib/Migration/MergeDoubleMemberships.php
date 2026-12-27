<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** One membership per person. Runs with every update; without doubles there is nothing to do. */
class MergeDoubleMemberships implements IRepairStep {
	/** Children whose waiting registrations the background job confirms: during an update the finance app may be off. */
	public const CONFIRMED = 'memberships_confirmed_by_merge';

	public function __construct(
		private MembershipService $memberships,
		private ModuleConfigService $config,
	) {
	}

	public function getName(): string {
		return 'Leiterrunde Events: merge memberships that were stored twice';
	}

	public function run(IOutput $output): void {
		$result = $this->memberships->mergeDoubles();
		if ($result['confirmed'] !== []) {
			$waiting = json_decode($this->config->get(self::CONFIRMED, '[]'), true) ?: [];
			$this->config->set(self::CONFIRMED, (string)json_encode(array_values(array_unique([...$waiting, ...$result['confirmed']]))));
		}
		if ($result['failed'] !== []) {
			$output->warning(count($result['failed']) . ' persons with several memberships could not be merged: ' . implode(', ', array_unique($result['failed'])));
		}
		$output->info($result['merged'] . ' memberships merged');
	}
}
