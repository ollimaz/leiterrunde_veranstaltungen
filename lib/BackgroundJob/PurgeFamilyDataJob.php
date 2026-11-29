<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class PurgeFamilyDataJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private FamilyService $families,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		try {
			$result = $this->families->purgeDue(time());
			if ($result['children'] > 0 || $result['guardians'] > 0) {
				$this->logger->info('Leiterrunde PurgeFamilyDataJob: purged {c} children, {g} guardians', [
					'c' => $result['children'], 'g' => $result['guardians'],
				]);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde PurgeFamilyDataJob: ' . $e->getMessage());
		}
	}
}
