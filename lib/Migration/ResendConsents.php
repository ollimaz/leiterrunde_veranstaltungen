<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** The website keeps a copy of the questions. If an update changes their wording, it needs them again. */
class ResendConsents implements IRepairStep {
	private const SENT = 'consent_wording';

	public function __construct(private ModuleConfigService $config, private EventMapper $events) {
	}

	public function getName(): string {
		return 'Send changed consent questions to the website';
	}

	public function run(IOutput $output): void {
		$wording = ConsentService::wording();
		if ($this->config->get(self::SENT) !== $wording) {
			$this->events->markPublishedForSync();
			$this->config->set(self::SENT, $wording);
		}
	}
}
