<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;

/**
 * Which information an event still lacks. Only what makes a difference for this
 * event: without registration on the website nobody has to enter a deadline.
 */
class EventGapsService {
	/** The team can say that an event does not need these. */
	public const OPTIONAL = ['location', 'description', 'leader', 'day_plan', 'fee', 'capacity', 'reg_deadline', 'age', 'flyer'];
	/** Placeholders without a value: families get the usual email instead, so this one always counts. */
	public const CONFIRMATION = 'confirmation';
	/** Always counts, too: without it nobody can be confirmed, see EventAccountService. */
	public const ACCOUNT = 'bank_account';

	public function __construct(
		private EventMapper $events,
		private EventTeamMapper $team,
		private EventFlyerMapper $flyers,
		private ScheduleEntryMapper $schedule,
		private MailContext $mailContext,
		private EventAccountService $account,
	) {
	}

	/** Events that are over or cancelled need nothing any more. */
	public static function counts(Event $event, string $today): bool {
		return $event->getStatus() !== 'cancelled' && EventArchiveService::lastDay($event) >= $today;
	}

	/**
	 * @param bool $emails whether the account may see the emails of events
	 * @return array{missing: list<string>, ignored: list<string>, placeholders: list<string>}
	 */
	public function forEvent(Event $event, bool $emails): array {
		$empty = $this->emptyFields($event);
		$ignored = array_values(array_intersect($empty, self::ignored($event)));
		$missing = array_values(array_diff($empty, $ignored));
		if ($this->account->missing($event)) {
			array_unshift($missing, self::ACCOUNT); // the most urgent one
		}
		$own = $emails ? MailText::confirmationText($event) : null;
		$placeholders = $own === null ? [] : MailText::missing($own['subject'] . $own['body'], $event, $this->mailContext->values($event));
		if ($placeholders !== []) {
			$missing[] = self::CONFIRMATION;
		}
		return ['missing' => $missing, 'ignored' => $ignored, 'placeholders' => $placeholders];
	}

	/** Remember whether the event needs this information. */
	public function setNeeded(Event $event, string $key, bool $needed): Event {
		if (!in_array($key, self::OPTIONAL, true)) {
			throw new ApiException('Unknown information', 422);
		}
		$ignored = array_diff(self::ignored($event), [$key]);
		if (!$needed) {
			$ignored[] = $key;
		}
		$event->setGapsIgnored($ignored === [] ? null : implode(',', $ignored));
		return $this->events->update($event);
	}

	/** @return list<string> */
	private static function ignored(Event $event): array {
		return array_values(array_intersect(self::OPTIONAL, explode(',', (string)$event->getGapsIgnored())));
	}

	/** @return list<string> */
	private function emptyFields(Event $event): array {
		$id = (int)$event->getId();
		$onWebsite = $event->getWebVisibility() !== Event::WEB_OFF;
		$registration = $onWebsite && $event->getRegOffAt() === null;
		$blank = static fn (?string $v) => trim((string)$v) === '';
		$checks = [
			'location' => $blank($event->getLocation()),
			'description' => $onWebsite && $blank($event->getDescription()),
			'leader' => !$this->hasLeader($id),
			'day_plan' => EventArchiveService::lastDay($event) > $event->getStartDate() && $this->schedule->findForEvent($id) === [],
			// 0 is a price: the event is free.
			'fee' => $registration && $event->getFee() === null,
			'capacity' => $registration && $event->getCapacity() === null,
			'reg_deadline' => $registration && $blank($event->getRegDeadline()),
			'age' => $registration && $event->getAgeMin() === null && $event->getAgeMax() === null,
			'flyer' => $registration && !$this->hasFlyer($id),
		];
		return array_keys(array_filter($checks));
	}

	private function hasLeader(int $eventId): bool {
		foreach ($this->team->findForEvent($eventId) as $member) {
			if (MailContext::isLeader($member->getRole())) {
				return true;
			}
		}
		return false;
	}

	/** One that waits for approval is there already; the approval is a task of its own. */
	private function hasFlyer(int $eventId): bool {
		foreach ($this->flyers->findForEvent($eventId) as $flyer) {
			if ($flyer->getStatus() !== EventFlyer::STATUS_REJECTED) {
				return true;
			}
		}
		return false;
	}
}
