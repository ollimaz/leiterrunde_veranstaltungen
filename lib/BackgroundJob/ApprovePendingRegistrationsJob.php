<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Migration\MergeDoubleMemberships;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class ApprovePendingRegistrationsJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private RegistrationApprovalService $approval,
		private EventSyncService $sync,
		private LoggerInterface $logger,
		private ModuleConfigService $config,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		try {
			$ids = [...$this->approval->approveDue(), ...$this->approval->approveAllWaiting()];
			// Claims that an update merged into a confirmed membership.
			$settled = json_decode($this->config->get(MergeDoubleMemberships::CONFIRMED, '[]'), true) ?: [];
			foreach ($settled as $childId) {
				array_push($ids, ...$this->approval->activateIfMember((int)$childId));
			}
			if ($settled !== []) {
				$this->config->set(MergeDoubleMemberships::CONFIRMED, '[]');
			}
			if ($ids !== []) {
				$this->sync->announceRegistrations();
				$this->logger->info('Leiterrunde ApprovePendingRegistrationsJob: activated {n} registrations', ['n' => count($ids)]);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde ApprovePendingRegistrationsJob: ' . $e->getMessage());
		}
	}
}
