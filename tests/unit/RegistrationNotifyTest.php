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
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Notification\Notifier;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationNotifyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RegistrationNotifyTest extends TestCase {
	/** Accounts of the persons 1 to 4. Person 4 has none, person 5 was deleted. */
	private const ACCOUNTS = [1 => 'kim', 2 => 'alex', 3 => 'noread', 4 => null];
	/** @var string[] */
	private array $notified = [];
	/** @var int[] */
	private array $team = [1, 1, 2, 3, 4, 5];

	private function access(): RegistrationAccessService {
		$perm = $this->createStub(PermissionService::class);
		$perm->method('has')->willReturnCallback(static fn (string $cap, ?string $uid = null) => $cap === 'registrations.read' && $uid !== 'noread' && $uid !== null);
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

	private function service(bool $enabled = true, bool $broken = false): RegistrationNotifyService {
		$manager = $this->createMock(IManager::class);
		$manager->method('defer')->willReturn(true);
		$manager->expects($enabled ? $this->once() : $this->never())->method('flush');
		$manager->method('createNotification')->willReturnCallback(function () {
			$n = $this->createStub(INotification::class);
			foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			$n->method('setUser')->willReturnCallback(function (string $uid) use ($n) {
				$this->notified[] = $uid;
				return $n;
			});
			return $n;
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
		return new RegistrationNotifyService($manager, $settings, $teams, $persons, $this->access(), $this->createStub(LoggerInterface::class));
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
		$n->method('getSubject')->willReturn(RegistrationNotifyService::SUBJECT);
		$n->method('getObjectId')->willReturn('7');
		$n->method('getUser')->willReturn($uid);
		foreach (['setParsedSubject', 'setParsedMessage', 'setIcon', 'setLink'] as $m) {
			$n->method($m)->willReturnCallback(function (string $v) use (&$out, $m, $n) {
				$out[$m] = $v;
				return $n;
			});
		}
		(new Notifier($factory, $this->createStub(\OCP\IURLGenerator::class), $regs, $events, $this->access()))->prepare($n, 'de');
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
}
