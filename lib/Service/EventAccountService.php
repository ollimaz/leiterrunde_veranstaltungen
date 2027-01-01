<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;

/**
 * An event that costs money needs a bank account: the confirmation tells families where to transfer the fee.
 * Until one is chosen, nobody gets confirmed. Families can still register, and confirmed registrations stay.
 */
class EventAccountService {
	public function __construct(
		private MailContext $context,
	) {
	}

	/** One that was deleted or switched off in the finance app does not count. */
	public function missing(Event $event): bool {
		return self::costsMoney($event) && $this->context->account($event->getBankAccountId()) === null;
	}

	/** Without the finance app there is nothing to choose from, and after the event nobody is stopped any more. */
	public function blocks(Event $event): bool {
		return EventArchiveService::lastDay($event) >= date('Y-m-d') && $this->missing($event) && $this->context->hasAccounts();
	}

	public function require(Event $event): void {
		if ($this->blocks($event)) {
			throw new ApiException('Choose a bank account for this event first. Until then, no registration can be confirmed.', 409);
		}
	}

	private static function costsMoney(Event $event): bool {
		return max([(float)$event->getFee(), ...array_map('floatval', array_column(TicketService::configured($event), 'price'))]) > 0;
	}
}
