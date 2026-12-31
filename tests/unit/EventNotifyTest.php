<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Notification\Notifier;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventNotifyTest extends TestCase {
	/** Accounts of the persons 1 to 4. Person 4 has none, person 5 was deleted. */
	private const ACCOUNTS = [1 => 'kim', 2 => 'alex', 3 => 'noread', 4 => null];
	/** @var string[] */
	private array $notified = [];
	private array $parameters = [];
	private int $replaced = 0;
	/** @var int[] */
	private array $team = [1, 1, 2, 3, 4, 5];

	private function access(): RegistrationAccessService {
		$perm = $this->createStub(PermissionService::class);
		$perm->method('has')->willReturnCallback(static fn (string $cap, ?string $uid = null) => in_array($cap, ['registrations.read', 'events.read'], true) && $uid !== 'noread' && $uid !== null);
		$teams = $this->createStub(EventTeamMapper::class);
		$teams->method('eventIdsForPerson')->willReturnCallback(fn (int $id) => in_array($id, $this->team, true) ? [3] : []);
		$persons = $this->createStub(PersonMapper::class);
		$persons->method('findByUserId')->willReturnCallback(static function (string $uid): ?Person {
			$id = array_search($uid, self::ACCOUNTS, true);
			$p = new Person();
			$p->setId((int)$id);
			return $id === false ? null : $p;
		});
		return new RegistrationAccessService($perm, $teams, $persons);
	}

	private function service(bool $enabled = true, bool $broken = false): EventNotifyService {
		$manager = $this->createMock(IManager::class);
		$manager->method('defer')->willReturn(true);
		$manager->expects($enabled ? $this->once() : $this->never())->method('flush');
		$manager->method('createNotification')->willReturnCallback(function () {
			$n = $this->createStub(INotification::class);
			foreach (['setApp', 'setDateTime', 'setObject'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			$n->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($n) {
				$this->parameters = $parameters;
				return $n;
			});
			$n->method('setUser')->willReturnCallback(function (string $uid) use ($n) {
				$this->notified[] = $uid;
				return $n;
			});
			return $n;
		});
		$manager->method('markProcessed')->willReturnCallback(function () {
			$this->replaced++;
		});
		if ($broken) {
			$manager->method('notify')->willThrowException(new \RuntimeException('down'));
		}
		$settings = $this->createStub(SettingsService::class);
		$settings->method('getBool')->willReturn($enabled);
		$teams = $this->createStub(EventTeamMapper::class);
		$teams->method('findForEvent')->willReturnCallback(fn () => array_map(static function (int $id) {
			$t = new EventTeam();
			$t->setPersonId($id);
			return $t;
		}, $this->team));
		$persons = $this->createStub(PersonMapper::class);
		$persons->method('find')->willReturnCallback(static function (int $id): Person {
			if (!array_key_exists($id, self::ACCOUNTS)) {
				throw new DoesNotExistException('gone');
			}
			$p = new Person();
			$p->setNcUserId(self::ACCOUNTS[$id]);
			return $p;
		});
		return new EventNotifyService($manager, $settings, $teams, $persons, $this->access(), $this->createStub(LoggerInterface::class));
	}

	private function registration(string $status = 'pending'): Registration {
		$r = new Registration();
		$r->setId(7);
		$r->setEventId(3);
		$r->setName('Mia Test');
		$r->setStatus($status);
		return $r;
	}

	public function testOnlyTeamMembersWhoMaySeeItAndEachOnce(): void {
		$this->service()->registered($this->registration());
		$this->assertSame(['kim', 'alex'], $this->notified);
	}

	public function testNothingWhenNotificationsAreSwitchedOff(): void {
		$this->service(false)->registered($this->registration());
		$this->assertSame([], $this->notified);
	}

	public function testAFailureNeverReachesTheRegistration(): void {
		$this->service(true, true)->registered($this->registration());
		$this->assertSame(['kim'], $this->notified);
	}

	private function prepare(?Registration $r, string $uid = 'kim'): array {
		$l = $this->createStub(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $t, array $p = []) => vsprintf($t, $p));
		$factory = $this->createStub(\OCP\L10N\IFactory::class);
		$factory->method('get')->willReturn($l);
		$regs = $this->createStub(RegistrationMapper::class);
		$r === null ? $regs->method('find')->willThrowException(new DoesNotExistException('gone')) : $regs->method('find')->willReturn($r);
		$event = new Event();
		$event->setId(3);
		$event->setTitle('Zeltlager');
		$events = $this->createStub(EventMapper::class);
		$events->method('find')->willReturn($event);
		$out = [];
		$n = $this->createStub(INotification::class);
		$n->method('getApp')->willReturn('leiterrunde_veranstaltungen');
		$n->method('getSubject')->willReturn(EventNotifyService::SUBJECT);
		$n->method('getObjectId')->willReturn('7');
		$n->method('getUser')->willReturn($uid);
		foreach (['setParsedSubject', 'setParsedMessage', 'setIcon', 'setLink'] as $m) {
			$n->method($m)->willReturnCallback(function (string $v) use (&$out, $m, $n) {
				$out[$m] = $v;
				return $n;
			});
		}
		(new Notifier($factory, $this->createStub(\OCP\IURLGenerator::class), $regs, $events, $this->access(), $this->createStub(\OCP\IUserManager::class)))->prepare($n, 'de');
		return $out;
	}

	public function testTheNameIsNotInTheSubject(): void {
		$out = $this->prepare($this->registration());
		$this->assertSame('New registration for Zeltlager', $out['setParsedSubject']);
		$this->assertSame('Mia Test · Pending approval', $out['setParsedMessage']);
		$this->assertStringEndsWith('#/detail/3', $out['setLink']);
		$this->assertStringEndsWith('Waiting list', $this->prepare($this->registration('waitlisted'))['setParsedMessage']);
	}

	public static function goneCases(): array {
		return ['deleted' => [null, 'kim'], 'cancelled' => ['cancelled', 'kim'], 'no permission' => ['active', 'noread'], 'not in the team' => ['active', 'stranger']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('goneCases')]
	public function testDisappears(?string $status, string $uid): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->prepare($status === null ? null : $this->registration($status), $uid);
	}

	private function event(): Event {
		$e = new Event();
		$e->setId(3);
		$e->setTitle('Zeltlager');
		$e->setStartDate('2027-03-01');
		$e->setEndDate('2027-03-05');
		return $e;
	}

	/** The entry is due on 2027-01-12, the event runs from 2027-03-01 to 2027-03-05. */
	public static function timelineDays(): array {
		return [
			'long before' => ['2027-01-08', null, false],
			'three days before' => ['2027-01-09', null, true],
			'on the day' => ['2027-01-12', null, true],
			'afterwards' => ['2027-01-13', null, false],
			'was due soon, moved away' => ['2027-01-05', '2027-01-06', true],
			'was due long ago' => ['2027-01-05', '2026-12-01', false],
			'day before the event' => ['2027-02-28', null, false],
			'first day of the event' => ['2027-03-01', null, true],
			'last day of the event' => ['2027-03-05', null, true],
			'after the event' => ['2027-03-06', null, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('timelineDays')]
	public function testTimelineOnlyMattersShortlyBeforeOrDuringTheEvent(string $today, ?string $before, bool $told): void {
		$this->service($told)->timelineChanged($this->event(), $this->milestone(), 'changed', 'kim', $today, $before);
		$this->assertSame($told ? ['alex'] : [], $this->notified);
	}

	private function milestone(): EventMilestone {
		$m = new EventMilestone();
		$m->setEventId(3);
		$m->setLabel('Bus buchen');
		$m->setDueDate('2027-01-12');
		return $m;
	}

	public function testTimelineReachesTheTeamExceptTheOneWhoChangedIt(): void {
		$this->service()->timelineChanged($this->event(), $this->milestone(), 'changed', 'kim', '2027-01-10');
		$this->assertSame(['alex'], $this->notified);
		$this->assertSame(1, $this->replaced, 'a newer change replaces the older one');
		$this->assertSame(['action' => 'changed', 'label' => 'Bus buchen', 'date' => '2027-01-12', 'user' => 'kim'], $this->parameters);
	}

	public function testTimelineIsSilentWhenSwitchedOff(): void {
		$this->service(false)->timelineChanged($this->event(), $this->milestone(), 'changed', 'kim', '2027-01-10');
		$this->assertSame([], $this->notified);
	}

	public function testAFailureNeverReachesTheTimeline(): void {
		$this->service(true, true)->timelineChanged($this->event(), $this->milestone(), 'added', 'someone', '2027-01-10');
		$this->assertSame(['kim'], $this->notified);
	}

	private function prepareTimeline(string $action, string $uid = 'alex', bool $exists = true, string $subject = EventNotifyService::TIMELINE, ?Event $event = null): array {
		$l = $this->createStub(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $t, array $p = []) => vsprintf($t, $p));
		$l->method('l')->willReturnCallback(static fn (string $type, \DateTime $d) => $d->format('d.m.Y'));
		$factory = $this->createStub(\OCP\L10N\IFactory::class);
		$factory->method('get')->willReturn($l);
		$event ??= $this->event();
		$events = $this->createStub(EventMapper::class);
		$exists ? $events->method('find')->willReturn($event) : $events->method('find')->willThrowException(new DoesNotExistException('gone'));
		$users = $this->createStub(\OCP\IUserManager::class);
		$users->method('getDisplayName')->willReturn('Kim');
		$urls = $this->createStub(\OCP\IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnArgument(0);
		$out = [];
		$n = $this->createStub(INotification::class);
		$n->method('getApp')->willReturn('leiterrunde_veranstaltungen');
		$n->method('getSubject')->willReturn($subject);
		$n->method('getSubjectParameters')->willReturn(['action' => $action, 'label' => '100 % Zuschuss', 'date' => '2027-01-12', 'user' => 'kim']);
		$n->method('getObjectId')->willReturn('3');
		$n->method('getUser')->willReturn($uid);
		foreach (['setParsedSubject', 'setParsedMessage', 'setIcon', 'setLink'] as $m) {
			$n->method($m)->willReturnCallback(function (string $v) use (&$out, $m, $n) {
				$out[$m] = $v;
				return $n;
			});
		}
		(new Notifier($factory, $urls, $this->createStub(RegistrationMapper::class), $events, $this->access(), $users))->prepare($n, 'de');
		return $out;
	}

	public function testTimelineSaysWhoChangedWhat(): void {
		$out = $this->prepareTimeline('changed');
		$this->assertSame('Timeline of Zeltlager changed', $out['setParsedSubject']);
		$this->assertSame('Kim changed "100 % Zuschuss", due on 12.01.2027.', $out['setParsedMessage']);
		$this->assertStringEndsWith('#/detail/3', $out['setLink']);
		$this->assertSame('Kim marked "100 % Zuschuss" as done.', $this->prepareTimeline('done')['setParsedMessage']);
		$this->assertSame('Kim deleted "100 % Zuschuss".', $this->prepareTimeline('deleted')['setParsedMessage']);
	}

	public static function timelineGone(): array {
		return ['event deleted' => ['alex', false], 'no permission' => ['noread', true], 'not in the team' => ['stranger', true]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('timelineGone')]
	public function testTimelineDisappears(string $uid, bool $exists): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->prepareTimeline('changed', $uid, $exists);
	}

	public function testPhotoReminderReachesWhoCanUpload(): void {
		$this->service()->photosOfTheDay($this->event(), static fn (string $uid) => $uid === 'alex');
		$this->assertSame(['alex'], $this->notified);
		$this->assertSame(1, $this->replaced, 'today replaces yesterday');
	}

	public function testPhotoReminderOpensTheFolderWhileThereIsOne(): void {
		$event = $this->event();
		$event->setPhotoFolderId(77);
		$out = $this->prepareTimeline('', 'alex', true, EventNotifyService::PHOTOS, $event);
		$this->assertSame('Zeltlager: upload the photos of the day', $out['setParsedSubject']);
		$this->assertSame('/index.php/f/77', $out['setLink']);
		$this->expectException(AlreadyProcessedException::class);
		$this->prepareTimeline('', 'alex', true, EventNotifyService::PHOTOS, $this->event());
	}
}
