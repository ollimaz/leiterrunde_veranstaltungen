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
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\TeamService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Sends planned emails, the rest of large ones, and those for later registrations. */
class EventMailJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private EventMailService $mails,
		private MailContext $context,
		private TeamService $team,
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
			$this->followTeams();
			$this->mails->run(120);
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde EventMailJob: ' . $e::class);
		}
	}

	/** The website keeps a copy of the bank details, so it has to hear about changes in the finance app. */
	private function followBankAccounts(): void {
		$state = hash('sha256', (string)json_encode([$this->context->hasAccounts(), $this->context->accounts()]));
		if ($state !== $this->config->get('bank_accounts_state')) {
			$this->events->markBankAccountsForSync();
			$this->config->set('bank_accounts_state', $state);
		}
	}

	/**
	 * The same for the names of the team: a person gets a new name in the core app, a role counts
	 * differently, or the event is over and the website must not show them any more.
	 */
	private function followTeams(): void {
		$today = date('Y-m-d');
		$old = json_decode($this->config->get('leaders_state', '{}'), true) ?: [];
		$new = [];
		foreach ($this->events->findPublishedFrom($today) as $event) {
			$new[(int)$event->getId()] = $this->team->state($event, $today);
		}
		foreach (array_keys($old + $new) as $id) {
			if (($new[$id] ?? null) !== ($old[$id] ?? null)) {
				$this->events->markForSync((int)$id);
			}
		}
		if ($new !== $old) {
			$this->config->set('leaders_state', (string)json_encode((object)$new));
		}
	}
}
