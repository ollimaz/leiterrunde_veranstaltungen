<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Once a day, in case TaskNamesListener missed a change. Asks nobody outside of this server. */
class NamesCheckJob extends TimedJob {
	public function __construct(ITimeFactory $time, private ConsentService $consents, private LoggerInterface $logger) {
		parent::__construct($time);
		$this->setInterval(24 * 60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		try {
			$this->consents->refreshNames();
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde NamesCheckJob: ' . $e->getMessage());
		}
	}
}
