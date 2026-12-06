<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventMilestoneService;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\TestCase;

class RecordingMilestoneMapper extends EventMilestoneMapper {
	/** @var Entity[] */
	public array $inserted = [];

	public function __construct() {
	}

	public function insert(Entity $entity): Entity {
		$this->inserted[] = $entity;
		return $entity;
	}
}

class EventMilestoneServiceTest extends TestCase {
	private function svc(): EventMilestoneService {
		return new EventMilestoneService();
	}

	public function testValidateSubsidy(): void {
		$data = $this->svc()->validate([
			'label' => ' Zuschuss Stadt ',
			'kind' => 'subsidy',
			'due_date' => '2027-05-01',
			'amount' => '250',
			'status' => 'in_progress',
			'notes' => 'Beleg folgt',
		]);
		$this->assertSame('Zuschuss Stadt', $data['label']);
		$this->assertSame('250.00', $data['amount']);
		$this->assertSame('in_progress', $data['status']);
	}

	public function testAmountOnlyKeptForSubsidies(): void {
		$data = $this->svc()->validate([
			'label' => 'Deadline',
			'kind' => 'deadline',
			'due_date' => '2027-05-01',
			'amount' => '250',
		]);
		$this->assertNull($data['amount']);
	}

	public function testRejectsInvalidDate(): void {
		$this->expectException(ApiException::class);
		$this->svc()->validate(['label' => 'x', 'kind' => 'deadline', 'due_date' => '01.05.2027']);
	}

	public function testRejectsNonexistentCalendarDate(): void {
		$this->expectException(ApiException::class);
		$this->svc()->validate(['label' => 'x', 'kind' => 'deadline', 'due_date' => '2027-02-31']);
	}

	public function testRejectsInvalidKind(): void {
		$this->expectException(ApiException::class);
		$this->svc()->validate(['label' => 'x', 'kind' => 'bogus', 'due_date' => '2027-05-01']);
	}

	public function testRejectsInvalidStatus(): void {
		$this->expectException(ApiException::class);
		$this->svc()->validate(['label' => 'x', 'kind' => 'deadline', 'due_date' => '2027-05-01', 'status' => 'bogus']);
	}

	public function testMaterializeUsesOffsets(): void {
		$event = new Event();
		$event->setId(7);
		$event->setStartDate('2027-08-10');
		$mapper = new RecordingMilestoneMapper();
		$this->svc()->materialize($event, [
			['label' => 'Zuschuss', 'kind' => 'subsidy', 'offset_days' => -30, 'amount' => 100],
			['label' => 'Nachbereitung', 'kind' => 'milestone', 'offset_days' => 7],
		], $mapper);
		$this->assertCount(2, $mapper->inserted);
		$this->assertSame('2027-07-11', $mapper->inserted[0]->getDueDate());
		$this->assertSame('2027-08-17', $mapper->inserted[1]->getDueDate());
		$this->assertSame(7, $mapper->inserted[0]->getEventId());
		$this->assertSame('100.00', $mapper->inserted[0]->getAmount());
	}
}
