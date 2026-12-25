<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests;

use OCA\Leiterrunde\Db\Person;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Module\VeranstaltungenModule;
use PHPUnit\Framework\TestCase;

class EventOptionsTest extends TestCase {
	private function options(?Person $person): array {
		$perm = $this->createMock(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('currentPerson')->willReturn($person);
		$rows = [];
		foreach ([1 => 'Zeltlager', 2 => 'Ausflug'] as $id => $title) {
			$e = new Event();
			$e->setId($id);
			$e->setTitle($title);
			$e->setStartDate('2027-07-0' . $id);
			$rows[] = $e;
		}
		$events = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$events->method('findAll')->willReturn($rows);
		$team = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper::class);
		$team->method('eventIdsForPerson')->with(7)->willReturn([2]);
		return (new VeranstaltungenModule($perm, $events,
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class),
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			teamMapper: $team))->eventOptions();
	}

	public function testMarksEventsOfTheOwnTeam(): void {
		$person = new Person();
		$person->setId(7);
		$this->assertSame([
			['id' => 1, 'title' => 'Zeltlager', 'start_date' => '2027-07-01', 'in_team' => false],
			['id' => 2, 'title' => 'Ausflug', 'start_date' => '2027-07-02', 'in_team' => true],
		], $this->options($person));
	}

	public function testAccountWithoutPerson(): void {
		$this->assertSame([false, false], array_column($this->options(null), 'in_team'));
	}
}
