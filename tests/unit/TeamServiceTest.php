<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\TeamService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

class TeamServiceTest extends TestCase {
	private const TODAY = '2027-01-01';
	private const NAMES = [1 => ['Anna', 'Muster'], 2 => ['Ben', 'Beispiel'], 3 => ['Cem', 'Test']];

	/** @var array<int, EventTeam> */
	private array $rows = [];
	private array $store = [];

	/** A new instance, like in the next request. */
	private function service(): TeamService {
		$team = $this->createStub(EventTeamMapper::class);
		$team->method('findForEvent')->willReturnCallback(fn (int $id) => array_values(array_filter($this->rows, static fn ($t) => $t->getEventId() === $id)));
		$team->method('findWithRole')->willReturnCallback(fn () => array_values(array_filter($this->rows, static fn ($t) => $t->getRole() !== null)));
		$team->method('distinctRoles')->willReturnCallback(fn () => array_values(array_unique(array_filter(array_map(static fn ($t) => $t->getRole(), $this->rows)))));
		$team->method('insert')->willReturnCallback(function (EventTeam $t) {
			$t->setId(max([0, ...array_keys($this->rows)]) + 1);
			return $this->rows[$t->getId()] = $t;
		});
		$team->method('delete')->willReturnCallback(function (EventTeam $t) {
			unset($this->rows[$t->getId()]);
			return $t;
		});
		$persons = $this->createStub(PersonMapper::class);
		$persons->method('find')->willReturnCallback(static function (int $id): Person {
			if (!isset(self::NAMES[$id])) {
				throw new DoesNotExistException('');
			}
			$p = new Person();
			$p->setFirstName(self::NAMES[$id][0]);
			$p->setLastName(self::NAMES[$id][1]);
			$p->setEmail('privat@example.org');
			$p->setMobile('0151 1');
			return $p;
		});
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $d = '') => $this->store[$k] ?? $d);
		$config->method('set')->willReturnCallback(function (string $k, string $v): void { $this->store[$k] = $v; });
		return new TeamService($config, $team, $persons);
	}

	private function row(int $person, ?string $role, int $event = 5): void {
		$t = new EventTeam();
		$t->setId(count($this->rows) + 1);
		$t->setEventId($event);
		$t->setPersonId($person);
		$t->setRole($role);
		$this->rows[$t->getId()] = $t;
	}

	private function event(): Event {
		$e = new Event();
		$e->setId(5);
		$e->setStartDate('2027-07-01');
		return $e;
	}

	private function roles(array $members): array {
		return array_column($members, 'roles', 'person_id');
	}

	private function refuses(callable $change): void {
		$before = [$this->store, array_map(static fn ($t) => $t->getRole(), $this->rows)];
		try {
			$change();
			$this->fail('accepted');
		} catch (ApiException) {
			$this->assertSame($before, [$this->store, array_map(static fn ($t) => $t->getRole(), $this->rows)]);
		}
	}

	public function testOnePersonCanHaveSeveralRoles(): void {
		$m = $this->service()->add(5, 1, ['Erste Hilfe', 'Leitung', 'Medizinische Person']);
		$this->assertSame(['Leitung', 'Erste Hilfe', 'Medizinische Person'], $m['roles']);
		$this->assertSame('Leitung, Erste Hilfe, Medizinische Person', $m['role']);
		$this->assertTrue($m['leader']);
		$id = $m['id'];
		$m = $this->service()->setRoles(5, $id, ['Küche']);
		$this->assertSame([$id, ['Küche'], false], [$m['id'], $m['roles'], $m['leader']]);
		$this->assertCount(1, $this->rows);
		$this->assertSame([[], null], [$this->service()->setRoles(5, $id, [])['roles'], $this->rows[$id]->getRole()]);
		// Adding somebody again keeps what they have.
		$this->service()->add(5, 1, ['Küche']);
		$this->assertSame([1 => ['Küche', 'Erste Hilfe']], $this->roles([$this->service()->add(5, 1, ['Erste Hilfe'])]));
		$this->service()->remove(5, $id);
		$this->assertSame([], $this->rows);
	}

	public function testOnlyKnownRolesAndOnlyThisEvent(): void {
		$this->row(1, 'Leitung', 6);
		$this->refuses(fn () => $this->service()->add(5, 2, ['Erfunden']));
		$this->refuses(fn () => $this->service()->setRoles(5, 1, ['Küche']));
		$this->refuses(fn () => $this->service()->remove(5, 1));
	}

	public function testWhoWasAddedTwiceBeforeIsOnePersonWithBothRoles(): void {
		$this->row(2, 'Betreuer/in');
		$this->row(1, null);
		$this->row(1, 'Lagerleitung');
		$this->row(1, 'Erste Hilfe');
		$members = $this->service()->members(5);
		$this->assertSame([1 => ['Erste Hilfe', 'Lagerleitung'], 2 => ['Betreuer/in']], $this->roles($members));
		$this->service()->setRoles(5, 2, ['Lagerleitung']);
		$this->assertCount(2, $this->rows);
	}

	public function testRolesTypedBeforeAreInTheListAndCloseVariantsCountAsInCharge(): void {
		$leads = ['Leitung', ' leitung ', 'Verantwortliche Leitung', 'Lagerleitung', 'Haupt-Leitung'];
		$not = ['Leiter/in', 'Betreuer/in', 'Stellvertretende Leitung', 'Küchenleitung', 'Leitung Küche'];
		foreach ([...$leads, ...$not] as $role) {
			$this->row(1, $role);
		}
		$service = $this->service();
		foreach ($leads as $role) {
			$this->assertTrue($service->isLeader($role), $role);
		}
		foreach ([null, '', ...$not] as $role) {
			$this->assertFalse($service->isLeader($role), (string)$role);
		}
		$this->assertContains(['name' => 'Haupt-Leitung', 'leader' => true], $service->roles());
	}

	public function testSavingTheListRenamesAndRemoves(): void {
		$this->row(1, 'Leitung');
		$this->row(1, 'Erste Hilfe');
		$this->row(2, 'Küche');
		$this->row(3, 'Küche', 6);
		$this->assertSame(2, array_column($this->service()->rolesWithUse(), 'used', 'name')['Küche']);
		// Two roles swap their names, one is gone.
		$this->service()->saveRoles([
			['name' => 'Erste Hilfe', 'leader' => true, 'was' => 'Leitung'],
			['name' => ' Leitung ', 'leader' => false, 'was' => 'Erste Hilfe'],
			['name' => 'Kiosk'],
		]);
		$service = $this->service();
		$this->assertSame(['Erste Hilfe', 'Leitung', 'Kiosk'], array_column($service->roles(), 'name'));
		$this->assertSame([1 => ['Erste Hilfe', 'Leitung'], 2 => []], $this->roles($service->members(5)));
		$this->assertSame([3 => []], $this->roles($service->members(6)), 'without a role, but still in the team');
		$this->assertTrue($service->isLeader('Erste Hilfe'));
		$this->assertFalse($service->isLeader('Leitung'));
	}

	public function testTheListMustMakeSense(): void {
		$this->row(1, 'Leitung');
		$lead = ['name' => 'Leitung', 'leader' => true];
		foreach ([
			[], [['name' => 'Küche']], [$lead, ['name' => 'leitung ']], [$lead, ['name' => ' ']], [$lead, 'x'],
			[$lead, ['name' => str_repeat('x', 61)]], [$lead, ...array_map(static fn (int $i) => ['name' => 'R' . $i], range(1, 30))],
		] as $bad) {
			$this->refuses(fn () => $this->service()->saveRoles($bad));
		}
	}

	public function testTheWebsiteGetsNamesOnlyAndTheTeamOnlyIfChosen(): void {
		$this->row(1, 'Leitung');
		$this->row(1, 'Medizinische Person');
		$this->row(2, 'Erste Hilfe');
		$this->row(9, 'Leitung'); // deleted in the core app
		$event = $this->event();
		$this->assertSame(['leaders' => ['Anna Muster'], 'others' => []], $this->service()->forWebsite($event, self::TODAY));
		$event->setWebTeam(Event::TEAM_ALL);
		$this->assertSame(['leaders' => ['Anna Muster'], 'others' => ['Ben Beispiel']], $this->service()->forWebsite($event, self::TODAY));
		$none = ['leaders' => [], 'others' => []];
		$this->assertSame($none, $this->service()->forWebsite($event, '2027-07-02'), 'over');
		$event->setWebVisibility(Event::WEB_OFF);
		$this->assertSame($none, $this->service()->forWebsite($event, self::TODAY));
		$event->setWebVisibility(Event::WEB_LIST);
		$event->setWebTeam(Event::TEAM_NONE);
		$this->assertSame($none, $this->service()->forWebsite($event, self::TODAY));
		$this->assertSame('Anna Muster', $this->service()->leaders(5));
	}

	public function testOnlyVisibleChangesNeedThePush(): void {
		$this->row(1, 'Leitung');
		$event = $this->event();
		$state = fn () => $this->service()->state($event, self::TODAY);
		$first = $state();
		$this->service()->add(5, 2, ['Küche']);
		$this->assertSame($first, $state());
		$this->service()->add(5, 2, ['Leitung']);
		$this->assertNotSame($first, $state());
	}
}
