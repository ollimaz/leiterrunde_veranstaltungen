<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Sends planned emails, the rest of large ones, and those for later registrations. */
class EventMailJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EventMailService $mails,
		private MailContext $context,
		private ModuleConfigService $config,
		private EventMapper $events,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(5 * 60);
	}

	protected function run($argument): void {
		try {
			$this->followBankAccounts();
			$this->followLeaders();
			$this->mails->run(120);
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde EventMailJob: ' . $e::class);
		}
	}

	/** The website keeps a copy of the bank details, so it has to hear about changes in the finance app. */
	private function followBankAccounts(): void {
		$state = hash('sha256', (string)json_encode($this->context->accounts()));
		if ($state !== $this->config->get('bank_accounts_state')) {
			$this->events->markBankAccountsForSync();
			$this->config->set('bank_accounts_state', $state);
		}
	}

	/** The same for the people in charge: their phone number or email may change in the core app. */
	private function followLeaders(): void {
		$old = json_decode($this->config->get('leaders_state', '{}'), true) ?: [];
		$new = [];
		foreach ($this->events->findPublishedWithConfirmation() as $event) {
			if (!MailText::confirmationNamesLeaders($event)) {
				continue;
			}
			$id = (int)$event->getId();
			$new[$id] = hash('sha256', (string)json_encode($this->context->leaders($id)));
			if ($new[$id] !== ($old[$id] ?? null)) {
				$this->events->markForSync($id);
			}
		}
		if ($new !== $old) {
			$this->config->set('leaders_state', (string)json_encode((object)$new));
		}
	}
}
