<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * The team of an event and its roles. A person has one row per role, or a single
 * row without a role. Roles with "leader" make somebody a person in charge, who is
 * named to the families, in emails and on the website.
 */
class TeamService {
	private const KEY = 'team_roles';
	private const MAX_ROLES = 30;
	private const MAX_LENGTH = 60;
	private const DEFAULTS = ['Leitung', 'Betreuer/in', 'Küche', 'Erste Hilfe', 'Medizinische Person'];
	/**
	 * Before the roles were configurable, everyone typed them freely. Until somebody saves the
	 * list, close variants count: "Stellvertretende Leitung" or "Leiter/in" must not match.
	 */
	private const LEADER_ROLE = '/^((verantwortliche|gesamt|haupt|lager|freizeit)[ -]?)?leitung$/iu';

	/** @var ?list<array{name: string, leader: bool}> */
	private ?array $roles = null;

	public function __construct(
		private ModuleConfigService $config,
		private EventTeamMapper $team,
		private PersonMapper $persons,
	) {
	}

	/* ---- roles ---- */

	/** @return list<array{name: string, leader: bool}> in the order of the settings */
	public function roles(): array {
		if ($this->roles === null) {
			$saved = json_decode($this->config->get(self::KEY), true);
			$roles = is_array($saved) ? $saved : array_map(static fn (string $r) => ['name' => $r, 'leader' => $r === self::DEFAULTS[0]], self::DEFAULTS);
			$known = array_map(static fn (array $r) => self::key($r['name']), $roles);
			// What the teams typed before; with a saved list there is nothing else.
			foreach ($this->team->distinctRoles() as $name) {
				if (self::key($name) !== '' && !in_array(self::key($name), $known, true)) {
					$known[] = self::key($name);
					$roles[] = ['name' => trim($name), 'leader' => !is_array($saved) && preg_match(self::LEADER_ROLE, trim($name)) === 1];
				}
			}
			$this->roles = array_values($roles);
		}
		return $this->roles;
	}

	/** @return list<array{name: string, leader: bool, used: int}> with the number of people who have it */
	public function rolesWithUse(): array {
		$used = [];
		foreach ($this->team->findWithRole() as $t) {
			$key = self::key($t->getRole());
			$used[$key] = ($used[$key] ?? 0) + 1;
		}
		return array_map(static fn (array $r) => $r + ['used' => $used[self::key($r['name'])] ?? 0], $this->roles());
	}

	/**
	 * Save the list. "was" is the name a role had before; people keep a role that gets a
	 * new name, and lose one that is no longer in the list.
	 * @param array<mixed> $input
	 */
	public function saveRoles(array $input): void {
		$old = array_map(static fn (array $r) => self::key($r['name']), $this->roles());
		$roles = [];
		$renamed = [];
		foreach ($input as $row) {
			$name = is_array($row) && is_string($row['name'] ?? null) ? trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $row['name'])) : '';
			if ($name === '' || mb_strlen($name) > self::MAX_LENGTH) {
				throw new ApiException('Every role needs a name with at most %s characters', 422, [(string)self::MAX_LENGTH]);
			}
			$key = self::key($name);
			if (isset($roles[$key])) {
				throw new ApiException('The role "%s" is in the list twice', 422, [$name]);
			}
			$roles[$key] = ['name' => $name, 'leader' => ($row['leader'] ?? false) === true];
			$was = is_string($row['was'] ?? null) ? self::key($row['was']) : '';
			if (in_array($was, $old, true) && !isset($renamed[$was])) {
				$renamed[$was] = $name;
			}
		}
		if (count($roles) > self::MAX_ROLES) {
			throw new ApiException('Too many roles', 422);
		}
		if (array_filter($roles, static fn (array $r) => $r['leader']) === []) {
			throw new ApiException('At least one role has to be in charge', 422);
		}
		$teams = [];
		foreach ($this->team->findWithRole() as $t) {
			$teams[$t->getEventId() . '-' . $t->getPersonId()][] = $t;
		}
		foreach ($teams as $rows) {
			$this->store($rows, array_filter(array_map(static fn (EventTeam $t) => $renamed[self::key($t->getRole())] ?? null, $rows)));
		}
		$this->config->set(self::KEY, (string)json_encode(array_values($roles), JSON_UNESCAPED_UNICODE));
		$this->roles = null;
	}

	public function isLeader(?string $role): bool {
		$found = $this->role($role);
		return $found !== null && $found['leader'];
	}

	/** @return ?array{name: string, leader: bool} */
	private function role(?string $name): ?array {
		foreach ($this->roles() as $r) {
			if (self::key($r['name']) === self::key($name)) {
				return $r;
			}
		}
		return null;
	}

	private static function key(?string $role): string {
		return mb_strtolower(trim((string)$role));
	}

	/* ---- team of an event ---- */

	/**
	 * Everyone once, people in charge first.
	 * @return list<array{id: int, event_id: int, person_id: int, roles: list<string>, role: ?string, leader: bool}>
	 */
	public function members(int $eventId): array {
		$rows = $eventId === 0 ? [] : $this->team->findForEvent($eventId);
		usort($rows, static fn (EventTeam $a, EventTeam $b) => $a->getId() <=> $b->getId());
		$byPerson = [];
		foreach ($rows as $t) {
			$byPerson[$t->getPersonId()][] = $t;
		}
		$out = [];
		foreach ($byPerson as $personId => $own) {
			$has = array_map(static fn (EventTeam $t) => self::key($t->getRole()), $own);
			$roles = array_values(array_filter($this->roles(), static fn (array $r) => in_array(self::key($r['name']), $has, true)));
			$names = array_column($roles, 'name');
			$out[] = [
				'id' => (int)$own[0]->getId(),
				'event_id' => $eventId,
				'person_id' => $personId,
				'roles' => $names,
				'role' => $names === [] ? null : implode(', ', $names), // for apps that know only one
				'leader' => in_array(true, array_column($roles, 'leader'), true),
			];
		}
		usort($out, static fn (array $a, array $b) => $b['leader'] <=> $a['leader'] ?: $a['id'] <=> $b['id']);
		return $out;
	}

	/** @return array{id: int, event_id: int, person_id: int, roles: list<string>, role: ?string, leader: bool} */
	public function member(int $eventId, int $memberId): array {
		foreach ($this->members($eventId) as $m) {
			if ($m['id'] === $memberId) {
				return $m;
			}
		}
		throw new ApiException('Not found', 404);
	}

	/**
	 * Add a person, or give somebody from the team more roles.
	 * @param array<mixed> $roles
	 */
	public function add(int $eventId, int $personId, array $roles): array {
		$rows = $this->rowsOf($eventId, $personId);
		if ($rows === []) {
			$t = new EventTeam();
			$t->setEventId($eventId);
			$t->setPersonId($personId);
			$wanted = $this->known($roles);
			$t->setRole(array_shift($wanted));
			$rows = [$this->team->insert($t)];
		}
		$this->store($rows, [...array_map(static fn (EventTeam $t) => $t->getRole(), $rows), ...$this->known($roles)]);
		return $this->ofPerson($eventId, $personId);
	}

	/** @param array<mixed> $roles */
	public function setRoles(int $eventId, int $memberId, array $roles): array {
		$personId = $this->member($eventId, $memberId)['person_id'];
		$this->store($this->rowsOf($eventId, $personId), $this->known($roles));
		return $this->ofPerson($eventId, $personId);
	}

	public function remove(int $eventId, int $memberId): void {
		foreach ($this->rowsOf($eventId, $this->member($eventId, $memberId)['person_id']) as $t) {
			$this->team->delete($t);
		}
	}

	private function ofPerson(int $eventId, int $personId): array {
		return array_values(array_filter($this->members($eventId), static fn (array $m) => $m['person_id'] === $personId))[0];
	}

	/** @return list<EventTeam> */
	private function rowsOf(int $eventId, int $personId): array {
		$rows = array_values(array_filter($this->team->findForEvent($eventId), static fn (EventTeam $t) => $t->getPersonId() === $personId));
		usort($rows, static fn (EventTeam $a, EventTeam $b) => $a->getId() <=> $b->getId());
		return $rows;
	}

	/** @param array<mixed> $roles @return list<string> */
	private function known(array $roles): array {
		$out = [];
		foreach ($roles as $name) {
			$role = is_string($name) ? $this->role($name) : null;
			if ($role === null) {
				throw new ApiException('Unknown role', 422);
			}
			$out[] = $role['name'];
		}
		return $out;
	}

	/**
	 * Make the rows of one person match the roles. The first row always stays, its id is the one of the member.
	 * @param non-empty-list<EventTeam> $rows
	 * @param array<?string> $roles
	 */
	private function store(array $rows, array $roles): void {
		$wanted = [];
		foreach ($roles as $role) {
			if (self::key($role) !== '') {
				$wanted[self::key($role)] ??= (string)$role;
			}
		}
		$wanted = array_values($wanted) ?: [null];
		foreach ($wanted as $i => $role) {
			if (!isset($rows[$i])) {
				$t = new EventTeam();
				$t->setEventId($rows[0]->getEventId());
				$t->setPersonId($rows[0]->getPersonId());
				$t->setRole($role);
				$this->team->insert($t);
			} elseif ($rows[$i]->getRole() !== $role) {
				$rows[$i]->setRole($role);
				$this->team->update($rows[$i]);
			}
		}
		foreach (array_slice($rows, count($wanted)) as $t) {
			$this->team->delete($t);
		}
	}

	/* ---- names for the families ---- */

	/** {leitung}: the names of the people in charge. */
	public function leaders(int $eventId): string {
		return MailText::names($this->names(array_filter($this->members($eventId), static fn (array $m) => $m['leader'])));
	}

	public function hasLeader(int $eventId): bool {
		return in_array(true, array_column($this->members($eventId), 'leader'), true);
	}

	/**
	 * What the website shows: names only, never a role, number or address. The rest of the
	 * team only if it was chosen for this event, and nobody once the event is over.
	 * @return array{leaders: list<string>, others: list<string>}
	 */
	public function forWebsite(Event $event, string $today): array {
		if ($event->getWebTeam() === Event::TEAM_NONE || $event->getWebVisibility() === Event::WEB_OFF || EventArchiveService::lastDay($event) < $today) {
			return ['leaders' => [], 'others' => []];
		}
		$members = $this->members((int)$event->getId());
		return [
			'leaders' => $this->names(array_filter($members, static fn (array $m) => $m['leader'])),
			'others' => $event->getWebTeam() === Event::TEAM_ALL ? $this->names(array_filter($members, static fn (array $m) => !$m['leader'])) : [],
		];
	}

	/** Changes whenever the website needs the event again because of its team. */
	public function state(Event $event, string $today): string {
		return hash('sha256', (string)json_encode([
			MailText::confirmationUses($event, 'leitung') ? $this->leaders((int)$event->getId()) : '',
			$this->forWebsite($event, $today),
		]));
	}

	/** @param array<array{person_id: int}> $members @return list<string> */
	private function names(array $members): array {
		$out = [];
		foreach ($members as $m) {
			try {
				$p = $this->persons->find($m['person_id']);
				$out[] = self::name($p);
			} catch (DoesNotExistException) {
				// Deleted in the core app, but still in the team.
			}
		}
		return array_values(array_filter($out));
	}

	private static function name(Person $p): string {
		return MailText::line($p->getFirstName() . ' ' . $p->getLastName());
	}
}
