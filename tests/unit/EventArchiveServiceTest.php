<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Attendance;
use OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\KioskService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use PHPUnit\Framework\TestCase;

class EventArchiveServiceTest extends TestCase {
	private int $closedUploads = 0;
	private Event $event;
	/** @var Registration[] */
	private array $regs = [];
	/** @var EventMilestone[] */
	private array $milestones = [];
	/** @var Attendance[] */
	private array $visits = [];
	/** @var int[] */
	private array $anonymized = [];
	/** @var Event[] */
	private array $announced = [];
	private ?ApiException $kioskRefuses = null;

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setId(5);
		$this->event->setTitle('Zeltlager');
		$this->event->setStartDate('2026-07-01');
		$this->event->setEndDate('2026-07-10');
		$this->event->setStatus('published');
		$this->event->setRemoteId('nc-5');
		$this->event->setFee('100.00');
		$this->event->setMailConfirmation('{}');
		// Child 1 belongs to a family with consent, child 2 to one without.
		foreach ([[1, 1, 'active'], [2, 2, 'active'], [3, 1, 'cancelled']] as [$id, $child, $status]) {
			$r = new Registration();
			$r->setId($id);
			$r->setEventId(5);
			$r->setChildId($child);
			$r->setGuardianId($child);
			$r->setStatus($status);
			$r->setPrice('100.00');
			$r->setPaymentState('paid');
			$this->regs[] = $r;
		}
	}

	private function service(): EventArchiveService {
		$events = $this->createStub(EventMapper::class);
		$events->method('find')->willReturnCallback(fn () => $this->event);
		$events->method('findAll')->willReturnCallback(fn () => [$this->event]);
		$events->method('locked')->willReturnCallback(static fn (int $id, callable $fn) => $fn());
		$events->method('update')->willReturnArgument(0);
		$milestones = $this->createStub(EventMilestoneMapper::class);
		$milestones->method('findForEvent')->willReturnCallback(fn () => $this->milestones);
		$milestones->method('findArchiveDue')->willReturnCallback(fn (string $day) => array_filter($this->milestones, static fn ($m) => $m->getDueDate() <= $day));
		$milestones->method('insert')->willReturnCallback(function ($m) { $m->setId(count($this->milestones) + 1); return $this->milestones[] = $m; });
		$milestones->method('update')->willReturnArgument(0);
		$regs = $this->createStub(RegistrationMapper::class);
		$regs->method('findForEvent')->willReturnCallback(fn () => $this->regs);
		$children = $this->createStub(ChildMapper::class);
		$children->method('findByIds')->willReturnCallback(static fn (array $ids) => array_map(static function (int $id) {
			$c = new Child();
			$c->setId($id);
			$c->setGuardianId($id);
			return $c;
		}, $ids));
		$guardians = $this->createStub(GuardianMapper::class);
		$guardians->method('findByIds')->willReturnCallback(static fn (array $ids) => array_map(static function (int $id) {
			$g = new Guardian();
			$g->setId($id);
			$g->setConsent($id === 1);
			return $g;
		}, $ids));
		$team = $this->createStub(EventTeamMapper::class);
		$team->method('findForEvent')->willReturn(array_map(static function (array $x) {
			$t = new EventTeam();
			$t->setPersonId($x[0]);
			$t->setRole($x[1]);
			return $t;
		}, [[7, 'Leitung'], [7, 'Erste Hilfe'], [8, null]]));
		$attendance = $this->createStub(AttendanceMapper::class);
		$attendance->method('insert')->willReturnCallback(fn ($a) => $this->visits[] = $a);
		$families = $this->createStub(FamilyService::class);
		$families->method('anonymizeRegistration')->willReturnCallback(function ($r) { $this->anonymized[] = $r->getId(); });
		$kiosk = $this->createStub(KioskService::class);
		$kiosk->method('archiveForEvent')->willReturnCallback(function () { if ($this->kioskRefuses) { throw $this->kioskRefuses; } });
		$sync = $this->createStub(EventSyncService::class);
		$sync->method('announceDeletion')->willReturnCallback(function ($e) { $this->announced[] = $e; });
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnArgument(1);
		$folders = $this->createStub(EventFolderService::class);
		$folders->method('closeUpload')->willReturnCallback(function (Event $e) { $this->closedUploads++; return $e; });
		return new EventArchiveService($events, $milestones, $regs, $children, $guardians, $team, $attendance, $this->createStub(PresaleAccessMapper::class),
			$families, $kiosk, $this->createStub(ScheduleService::class), $this->createStub(EventMailService::class), $sync, $config, $folders,
			$this->createStub(AuditService::class), $this->createStub(\Psr\Log\LoggerInterface::class));
	}

	public function testKeepsOnlyVisitsWithConsentAndErasesTheRest(): void {
		$this->service()->archive(5, false, '2026-10-08');
		$this->assertSame([1, 2, 3], $this->anonymized);
		$this->assertSame(1, $this->closedUploads);
		$this->assertSame([[7, null, 'Leitung, Erste Hilfe'], [8, null, null], [null, 1, null]],
			array_map(static fn ($a) => [$a->getPersonId(), $a->getChildId(), $a->getRole()], $this->visits));
		$this->assertSame('archived', $this->event->getStatus());
		$this->assertNotNull($this->event->getArchivedAt());
		$this->assertNull($this->event->getRemoteId());
		$this->assertNull($this->event->getMailConfirmation());
		$this->assertSame('done', $this->milestones[0]->getStatus());
		// The website hears about the event as it was, otherwise it would not be told at all.
		$this->assertSame(['nc-5'], array_map(static fn ($e) => $e->getRemoteId(), $this->announced));
	}

	public function testNotBeforeTheLastDayIsOver(): void {
		$this->expectExceptionMessage('Only finished events can be archived');
		$this->service()->archive(5, true, '2026-07-10');
	}

	public function testOpenPaymentsStopItUnlessTheTeamAgrees(): void {
		$this->regs[1]->setPaymentState('open');
		try {
			$this->service()->archive(5, false, '2026-10-08');
			$this->fail('archived despite an open payment');
		} catch (ApiException $e) {
			$this->assertSame(409, $e->getStatus());
		}
		$this->assertSame([], $this->anonymized);
		$this->service()->archive(5, true, '2026-10-08');
		$this->assertSame([1, 2, 3], $this->anonymized);
	}

	public function testRegularRunSkipsWhatIsStillOpen(): void {
		$service = $this->service();
		$service->plan($this->event, '2026-10-08', '2026-07-01');
		$this->assertSame(0, $service->runDue('2026-10-07'));
		$this->kioskRefuses = new ApiException('pocket money', 422);
		$this->assertSame(0, $service->runDue('2026-10-08'));
		$this->assertSame([], $this->announced);
		$this->assertSame('open', $this->milestones[0]->getStatus());
		$this->kioskRefuses = null;
		$this->assertSame(1, $service->runDue('2026-10-08'));
	}

	public function testTheDateFollowsTheEvent(): void {
		$service = $this->service();
		$this->assertSame('2026-10-08', $service->suggestedDate($this->event, '2026-01-01'));
		$this->assertSame('2027-01-15', $service->suggestedDate($this->event, '2027-01-01')); // never at once
		$service->plan($this->event, '2026-10-08', '2026-01-01');
		$service->plan($this->event, '2026-10-01', '2026-01-01');
		$this->assertCount(1, $this->milestones);
		$this->event->setEndDate('2026-07-12');
		$service->follow($this->event, '2026-07-01', '2026-07-10', '2026-01-01');
		$this->assertSame('2026-10-03', $this->milestones[0]->getDueDate());
	}

	public function testExistingEventsGetADateWithAMonthOfNotice(): void {
		$service = $this->service();
		$this->assertSame(1, $service->planExisting('2027-03-01'));
		$this->assertSame('2027-03-31', $this->milestones[0]->getDueDate());
		$this->assertSame(0, $service->planExisting('2027-03-02')); // keeps what is there
		$this->assertSame('2027-03-31', $this->milestones[0]->getDueDate());
	}

	public function testRejectsDatesBeforeTheEnd(): void {
		$this->expectException(ApiException::class);
		$this->service()->plan($this->event, '2026-07-10', '2026-01-01');
	}
}
