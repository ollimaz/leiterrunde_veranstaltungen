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

class ScheduleServiceTest extends TestCase {
	private MemoryScheduleMapper $mapper;
	/** @var int[] */
	private array $team = [7];

	private function svc(): ScheduleService {
		$this->mapper ??= new MemoryScheduleMapper();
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
		return new ScheduleService($this->mapper, $team, $persons);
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
			'description' => null, 'location' => null, 'group_name' => 'Zelt 3', 'responsible' => [['person_id' => 7, 'person_name' => 'Person 7']],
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
}
