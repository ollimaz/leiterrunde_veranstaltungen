<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntry;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventGapsService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use PHPUnit\Framework\TestCase;

class EventGapsServiceTest extends TestCase {
	private Event $event;
	private ?string $role = null;
	private ?string $flyer = null;
	private array $plan = [];

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setId(5);
		$this->event->setTitle('Zeltlager');
		$this->event->setStartDate('2027-07-01');
		$this->event->setEndDate('2027-07-10');
	}

	private function service(): EventGapsService {
		$events = $this->createStub(EventMapper::class);
		$events->method('update')->willReturnArgument(0);
		$team = $this->createStub(EventTeamMapper::class);
		$team->method('findForEvent')->willReturnCallback(function () {
			$t = new EventTeam();
			$t->setRole($this->role);
			return [$t];
		});
		$flyers = $this->createStub(EventFlyerMapper::class);
		$flyers->method('findForEvent')->willReturnCallback(function () {
			$f = new EventFlyer();
			$f->setStatus((string)$this->flyer);
			return $this->flyer === null ? [] : [$f];
		});
		$schedule = $this->createStub(ScheduleEntryMapper::class);
		$schedule->method('findForEvent')->willReturnCallback(fn () => $this->plan);
		$context = $this->createStub(MailContext::class);
		$context->method('values')->willReturn(['leitung' => 'Mia Muster', 'versicherung' => '']);
		return new EventGapsService($events, $team, $flyers, $schedule, $context);
	}

	private function missing(bool $emails = true): array {
		return $this->service()->forEvent($this->event, $emails)['missing'];
	}

	public function testANewEventLacksEverything(): void {
		$this->assertSame(EventGapsService::OPTIONAL, $this->missing());
	}

	public function testNothingIsMissingOnceItIsFilledIn(): void {
		$this->event->setLocation('Eifel');
		$this->event->setDescription('Zehn Tage zelten');
		$this->event->setFee('0.00'); // free is a price, too
		$this->event->setCapacity(40);
		$this->event->setRegDeadline('2027-06-01');
		$this->event->setAgeMin(8);
		$this->role = 'Leitung';
		$this->flyer = EventFlyer::STATUS_PENDING;
		$this->plan = [new ScheduleEntry()];
		$this->assertSame([], $this->missing());
		$this->flyer = EventFlyer::STATUS_REJECTED;
		$this->role = 'Betreuer/in';
		$this->assertSame(['leader', 'flyer'], $this->missing());
	}

	public function testOnlyWhatTheEventNeeds(): void {
		$this->event->setEndDate(null);
		$this->event->setRegOffAt(1);
		$this->assertSame(['location', 'description', 'leader'], $this->missing());
		$this->event->setRegOffAt(null);
		$this->event->setWebVisibility(Event::WEB_OFF);
		$this->assertSame(['location', 'leader'], $this->missing());
	}

	public function testTheTeamCanSayThatSomethingIsNotNeeded(): void {
		$service = $this->service();
		$service->setNeeded($this->event, 'flyer', false);
		$service->setNeeded($this->event, 'flyer', false);
		$service->setNeeded($this->event, 'age', false);
		$this->assertSame('flyer,age', $this->event->getGapsIgnored());
		$this->assertNotContains('flyer', $this->missing());
		$this->assertSame(['age', 'flyer'], $service->forEvent($this->event, true)['ignored']);
		$service->setNeeded($this->event, 'flyer', true);
		$this->assertContains('flyer', $this->missing());
		$service->setNeeded($this->event, 'age', true);
		$this->assertNull($this->event->getGapsIgnored());
	}

	public function testOnlyKnownInformationCanBeLeftOut(): void {
		$this->expectException(ApiException::class);
		$this->service()->setNeeded($this->event, EventGapsService::CONFIRMATION, false);
	}

	public function testAConfirmationWithGapsIsShownToWhoeverSeesEmails(): void {
		$this->event->setMailConfirmation((string)json_encode(['subject' => 'Hallo', 'body' => '{leitung} {treffpunkt} {versicherung} {kind}']));
		$row = $this->service()->forEvent($this->event, true);
		$this->assertContains('confirmation', $row['missing']);
		$this->assertSame(['treffpunkt', 'versicherung'], $row['placeholders']);
		$this->assertNotContains('confirmation', $this->missing(false));
	}

	public function testEventsThatAreOverOrCancelledNeedNothing(): void {
		$this->assertTrue(EventGapsService::counts($this->event, '2027-07-10'));
		$this->assertFalse(EventGapsService::counts($this->event, '2027-07-11'));
		$this->event->setStatus('cancelled');
		$this->assertFalse(EventGapsService::counts($this->event, '2027-01-01'));
	}
}
