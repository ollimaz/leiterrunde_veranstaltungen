<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Archives events on the date from their timeline. */
class ArchiveEventsJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EventArchiveService $archive,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(12 * 60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		try {
			$this->archive->runDue(date('Y-m-d'));
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde ArchiveEventsJob: ' . $e->getMessage());
		}
	}
}
