<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventDuty;
use OCA\LeiterrundeVeranstaltungen\Db\EventDutyMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntry;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\TestCase;

class MemoryScheduleMapper extends ScheduleEntryMapper {
	/** @var ScheduleEntry[] */
	public array $rows = [];

	public function __construct() {
	}

	public function insert(Entity $entity): Entity {
		$entity->setId(count($this->rows) + 1);
		return $this->rows[] = $entity;
	}

	public function update(Entity $entity): Entity {
		return $entity;
	}

	public function findInEvent(int $id, int $eventId): ScheduleEntry {
		return $this->rows[$id - 1];
	}

	public function findForEvent(int $eventId): array {
		return $this->rows;
	}
}

class MemoryDutyMapper extends EventDutyMapper {
	/** @var EventDuty[] */
	public array $rows = [];

	public function __construct() {
	}

	public function findForEvent(int $eventId): array {
		return $this->rows;
	}

	public function replaceForEvent(int $eventId, array $duties): void {
		$this->rows = $duties;
	}
}

class ScheduleServiceTest extends TestCase {
	private MemoryDutyMapper $duties;
	private MemoryScheduleMapper $mapper;
	/** @var int[] */
	private array $team = [7];

	private function svc(): ScheduleService {
		$this->mapper ??= new MemoryScheduleMapper();
		$this->duties ??= new MemoryDutyMapper();
		$team = $this->createStub(EventTeamMapper::class);
		$team->method('findForEvent')->willReturnCallback(fn () => array_map(static function (int $id) {
			$t = new EventTeam();
			$t->setPersonId($id);
			return $t;
		}, $this->team));
		$persons = $this->createStub(PersonMapper::class);
		$persons->method('find')->willReturnCallback(static function (int $id) {
			$p = new Person();
			$p->setFirstName('Person');
			$p->setLastName((string)$id);
			return $p;
		});
		return new ScheduleService($this->mapper, $team, $persons, $this->duties);
	}

	private function event(string $start = '2027-07-24', ?string $end = '2027-07-26'): Event {
		$e = new Event();
		$e->setId(3);
		$e->setStartDate($start);
		$e->setEndDate($end);
		return $e;
	}

	private function dates(): array {
		return array_map(static fn ($r) => $r->getDay(), $this->mapper->rows);
	}

	public function testCreatesOneEntryPerDay(): void {
		$out = $this->svc()->create($this->event(), [
			'title' => ' Tischdienst ', 'dates' => ['2027-07-24', '2027-07-26', '2027-07-24'], 'start_time' => '12:00',
			'group_name' => 'Zelt 3', 'person_ids' => [7], 'location' => '',
		]);
		$this->assertCount(2, $out);
		$this->assertSame([
			'id' => 2, 'event_id' => 3, 'date' => '2027-07-26', 'start_time' => '12:00', 'end_time' => null, 'title' => 'Tischdienst',
			'description' => null, 'location' => null, 'group_name' => 'Zelt 3', 'duty' => null, 'duty_name' => null, 'person_ids' => [7], 'responsible' => [['person_id' => 7, 'person_name' => 'Person 7']],
		], $out[1]);
	}

	/** @dataProvider invalid */
	public function testRejects(array $change): void {
		$this->expectException(ApiException::class);
		$this->svc()->create($this->event(), $change + ['title' => 'Essen', 'dates' => ['2027-07-24']]);
	}

	public static function invalid(): array {
		return [
			'no title' => [['title' => ' ']],
			'title is a list' => [['title' => ['x']]],
			'title too long' => [['title' => str_repeat('x', 201)]],
			'no day' => [['dates' => []]],
			'too many days' => [['dates' => array_fill(0, 61, '2027-07-24')]],
			'day is not text' => [['dates' => [5]]],
			'impossible day' => [['dates' => ['2027-07-32']]],
			'before the event' => [['dates' => ['2027-07-23']]],
			'after the event' => [['dates' => ['2027-07-24', '2027-07-27']]],
			'impossible time' => [['start_time' => '24:00']],
			'end without start' => [['end_time' => '10:00']],
			'person outside the team' => [['person_ids' => [8]]],
			'unknown duty' => [['duty' => 'cook']],
			'person is not a number' => [['person_ids' => ['7']]],
		];
	}

	public function testNothingIsStoredIfOneDayIsWrong(): void {
		try {
			$this->svc()->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24', '2027-07-27']]);
			$this->fail('must be rejected');
		} catch (ApiException) {
			$this->assertSame([], $this->mapper->rows);
		}
	}

	public function testNightWatchMayEndAfterMidnight(): void {
		$out = $this->svc()->create($this->event(), ['title' => 'Nachtwache', 'dates' => ['2027-07-24'], 'start_time' => '22:00', 'end_time' => '02:00']);
		$this->assertSame('02:00', $out[0]['end_time']);
	}

	public function testUpdateKeepsWhatIsNotSent(): void {
		$svc = $this->svc();
		$svc->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24'], 'start_time' => '12:00', 'person_ids' => [7]]);
		[$before, $after] = $svc->update($this->event(), 1, ['title' => 'Grillen', 'start_time' => null]);
		$this->assertSame('Essen', $before['title']);
		$this->assertSame('Grillen', $after['title']);
		$this->assertNull($after['start_time']);
		$this->assertSame([7], array_column($after['responsible'], 'person_id'));
	}

	public function testWhoeverLeavesTheTeamIsNoLongerResponsible(): void {
		$svc = $this->svc();
		$svc->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24'], 'person_ids' => [7]]);
		$this->team = [];
		$this->assertSame([], $svc->list($this->event())[0]['responsible']);
		$this->assertSame('Grillen', $svc->update($this->event(), 1, ['title' => 'Grillen'])[1]['title']);
	}

	public function testThePlanMovesWithTheEvent(): void {
		$svc = $this->svc();
		$svc->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24', '2027-07-26']]);
		$svc->follow($this->event('2027-07-31', '2027-08-02'), '2027-07-24', '2027-07-26');
		$this->assertSame(['2027-07-31', '2027-08-02'], $this->dates());
	}

	public function testThePlanStaysIfOnlyOneEndMoves(): void {
		$svc = $this->svc();
		$svc->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24', '2027-07-26']]);
		$svc->follow($this->event('2027-07-23'), '2027-07-24', '2027-07-26');
		$svc->follow($this->event('2027-07-24', '2027-07-25'), '2027-07-24', '2027-07-26');
		$this->assertSame(['2027-07-24', '2027-07-26'], $this->dates());
		// Left outside, but still editable.
		$this->assertSame('Grillen', $svc->update($this->event('2027-07-24', '2027-07-25'), 2, ['title' => 'Grillen'])[1]['title']);
	}

	public function testOneDayEventWithoutEnd(): void {
		$svc = $this->svc();
		$svc->create($this->event('2027-07-24', null), ['title' => 'Essen', 'dates' => ['2027-07-24']]);
		$svc->follow($this->event('2027-07-20', null), '2027-07-24', null);
		$this->assertSame(['2027-07-20'], $this->dates());
	}

	public function testWhoeverHasTheDutyIsResponsible(): void {
		$this->team = [7, 8];
		$svc = $this->svc();
		$roster = $svc->saveRoster($this->event(), [['date' => '2027-07-24', 'duty' => 'kitchen', 'person_id' => 8]]);
		$this->assertSame([['date' => '2027-07-24', 'duty' => 'kitchen', 'duty_name' => 'Kitchen duty', 'person_id' => 8, 'person_name' => 'Person 8']], $roster);
		[$first, $second] = $svc->create($this->event(), ['title' => 'Essen', 'dates' => ['2027-07-24', '2027-07-25'], 'duty' => 'kitchen', 'person_ids' => [7, 8]]);
		$this->assertSame([8, 7], array_column($first['responsible'], 'person_id'), 'nobody is named twice');
		$this->assertSame([7, 8], array_column($second['responsible'], 'person_id'));
		// Saving the form must not turn the duty of one day into a fixed person.
		$this->assertSame([7, 8], $svc->update($this->event(), 1, ['title' => 'Grillen'])[1]['person_ids']);
	}

	public function testKioskDutyOnlyWithKioskAndSurvivesSwitchingItOff(): void {
		$svc = $this->svc();
		$on = $this->event();
		$on->setKioskEnabled(1);
		$kiosk = ['date' => '2027-07-24', 'duty' => 'kiosk', 'person_id' => 7];
		$this->assertCount(1, $svc->saveRoster($on, [$kiosk]));
		$this->assertSame([], $svc->roster($this->event()));
		$svc->saveRoster($this->event(), [['date' => '2027-07-24', 'duty' => 'leader', 'person_id' => 7]]);
		$this->assertCount(2, $svc->roster($on));
	}

	/** @dataProvider invalidDuties */
	public function testRejectsDuties(array $row): void {
		$this->expectException(ApiException::class);
		$this->svc()->saveRoster($this->event(), [$row + ['date' => '2027-07-24', 'duty' => 'leader', 'person_id' => 7]]);
	}

	public static function invalidDuties(): array {
		return [[['person_id' => 9]], [['person_id' => '7']], [['duty' => 'x']], [['duty' => null]], [['date' => '2027-08-24']], [['date' => null]]];
	}

	public function testDutiesMoveWithTheEvent(): void {
		$svc = $this->svc();
		$svc->saveRoster($this->event(), [['date' => '2027-07-24', 'duty' => 'leader', 'person_id' => 7]]);
		$moved = $this->event('2027-07-31', '2027-08-02');
		$svc->follow($moved, '2027-07-24', '2027-07-26');
		$this->assertSame(['2027-07-31'], array_column($svc->roster($moved), 'date'));
	}

	public function testNormalDayFillsTheEventOnce(): void {
		$plan = ScheduleService::normalizePlan([
			['title' => 'Wecken', 'start_time' => '08:00', 'days' => 'not_first'],
			['title' => 'Mittagessen', 'start_time' => '12:30', 'duty' => 'kitchen'],
			['title' => 'Abendessen', 'start_time' => '18:30', 'days' => 'not_last'],
			['title' => 'Ausflug', 'days' => 'middle'],
		]);
		$svc = $this->svc();
		$this->assertSame(8, $svc->applyPlan($this->event(), $plan));
		$titles = [];
		foreach ($this->mapper->rows as $r) {
			$titles[$r->getDay()][] = $r->getTitle();
		}
		$this->assertSame(['Mittagessen', 'Abendessen'], $titles['2027-07-24']);
		$this->assertSame(['Wecken', 'Mittagessen', 'Abendessen', 'Ausflug'], $titles['2027-07-25']);
		$this->assertSame(['Wecken', 'Mittagessen'], $titles['2027-07-26']);
		$this->assertSame('kitchen', $this->mapper->rows[0]->getDuty());
		$this->assertSame(0, $svc->applyPlan($this->event(), $plan));
		$this->assertSame(2, $svc->applyPlan($this->event('2027-07-24', '2027-07-27'), $plan, ['2027-07-27']));
	}

	/** @dataProvider invalidPlans */
	public function testRejectsNormalDay(mixed $plan): void {
		$this->expectException(ApiException::class);
		ScheduleService::normalizePlan($plan);
	}

	public static function invalidPlans(): array {
		return [['x'], [['a' => []]], [['x']], [[['title' => '']]], [[['title' => 'Essen', 'days' => 'never']]], [[['title' => 'Essen', 'start_time' => '8']]], [array_fill(0, 51, ['title' => 'Essen'])]];
	}

	public function testAChangeForAllDaysOnlyTakesWhatChanged(): void {
		$this->team = [7, 8];
		$svc = $this->svc();
		$svc->create($this->event(), ['title' => 'Frühstück', 'dates' => ['2027-07-24', '2027-07-25', '2027-07-26'], 'start_time' => '08:30', 'person_ids' => [7]]);
		$svc->update($this->event(), 2, ['person_ids' => [8]]);
		$svc->update($this->event(), 3, ['start_time' => '10:00']);
		$svc->update($this->event(), 1, ['start_time' => '09:00', 'location' => 'Zelt', 'same_days' => true]);
		[$first, $second, $special] = $svc->list($this->event());
		$this->assertSame(['09:00', '09:00', '10:00'], [$first['start_time'], $second['start_time'], $special['start_time']]);
		$this->assertSame(['Zelt', [8], '2027-07-25'], [$second['location'], $second['person_ids'], $second['date']]);
		$this->assertNull($special['location']);
	}
}
