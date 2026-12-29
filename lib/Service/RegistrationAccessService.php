<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;

/**
 * registrations.read shows who is registered. Everything else about a
 * registration is for the team of the event, and for registrations.details.
 */
class RegistrationAccessService {
	/** @var array<string, int[]> user → events with this user in the team */
	private array $teams = [];

	public function __construct(
		private PermissionService $perm,
		private EventTeamMapper $team,
		private PersonMapper $persons,
	) {
	}

	public function seesDetails(int $eventId): bool {
		if (!$this->perm->has('registrations.read')) {
			return false;
		}
		return $this->perm->has('registrations.details') || in_array($eventId, $this->ownEvents(), true);
	}

	/** The same for another account, for notifications: nobody has to be logged in there. */
	public function userSeesDetails(string $uid, int $eventId): bool {
		if (!$this->perm->has('registrations.read', $uid)) {
			return false;
		}
		return $this->perm->has('registrations.details', $uid) || in_array($eventId, $this->eventsOf($uid), true);
	}

	/** The team of the event, as long as the account may see events. */
	public function userSeesTimeline(string $uid, int $eventId): bool {
		return $this->perm->has('events.read', $uid) && in_array($eventId, $this->eventsOf($uid), true);
	}

	/** @throws ApiException */
	public function requireDetails(int $eventId): void {
		$this->perm->require('registrations.read');
		if (!$this->seesDetails($eventId)) {
			throw new ApiException('Only the team of this event can see and change its registrations', 403);
		}
	}

	/** What everyone with registrations.read may know. */
	public static function nameOnly(Registration $r): array {
		return [
			'id' => $r->getId(),
			'event_id' => $r->getEventId(),
			'name' => $r->getName(),
			'status' => $r->getStatus(),
			'limited' => true,
		];
	}

	/**
	 * Only a person linked to the account counts. PermissionService::currentPerson() also
	 * accepts the same email address, but users can change that one themselves.
	 * @return int[]
	 */
	private function ownEvents(): array {
		return $this->eventsOf($this->perm->requireLoggedIn()->getUID());
	}

	/** @return int[] */
	private function eventsOf(string $uid): array {
		if (!isset($this->teams[$uid])) {
			$person = $this->persons->findByUserId($uid);
			$this->teams[$uid] = $person === null ? [] : $this->team->eventIdsForPerson($person->getId());
		}
		return $this->teams[$uid];
	}
}
