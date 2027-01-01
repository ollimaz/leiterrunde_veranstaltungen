<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Listener;

use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * The privacy notice shows names from the task list. If one changed, the website
 * gets the text with the next SyncRetryJob: one update, even if a whole round
 * took on tasks in the meantime.
 */
class TaskNamesListener implements IEventListener {
	public function __construct(private ConsentService $consents, private LoggerInterface $logger) {
	}

	public function handle(Event $event): void {
		try {
			$this->consents->refreshNames();
		} catch (\Throwable $e) {
			// Saving the task or the person must not fail because of this; NamesCheckJob looks again.
			$this->logger->warning('Leiterrunde names: ' . $e->getMessage());
		}
	}
}
