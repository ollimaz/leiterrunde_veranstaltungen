<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\ChildService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use PHPUnit\Framework\TestCase;

class ChildServiceTest extends TestCase {
	private const NOW = 1798000000; // 2026-12-23

	/** @var array<int, Child> */
	private array $children = [];
	/** @var array<int, Guardian> */
	private array $guardians = [];
	/** @var Registration[] */
	private array $regs = [];
	private array $cleared = [];

	private function service(string $eventEnd = '2027-08-01'): ChildService {
		$db = 'OCA\\LeiterrundeVeranstaltungen\\Db\\';
		$cm = $this->createStub($db . 'ChildMapper');
		$cm->method('find')->willReturnCallback(fn (int $id) => $this->children[$id]);
		$cm->method('findForGuardian')->willReturnCallback(fn (int $g) => array_values(array_filter($this->children, static fn ($c) => $c->getGuardianId() === $g)));
		$cm->method('update')->willReturnArgument(0);
		$cm->method('delete')->willReturnCallback(function ($c) { unset($this->children[$c->getId()]); return $c; });
		$gm = $this->createStub($db . 'GuardianMapper');
		$gm->method('find')->willReturnCallback(fn (int $id) => $this->guardians[$id]);
		$gm->method('insert')->willReturnCallback(function ($g) { $g->setId(99); return $this->guardians[99] = $g; });
		$gm->method('update')->willReturnArgument(0);
		$rm = $this->createStub($db . 'RegistrationMapper');
		$rm->method('findForChild')->willReturnCallback(fn (int $id) => array_values(array_filter($this->regs, static fn ($r) => $r->getChildId() === $id)));
		$rm->method('update')->willReturnArgument(0);
		$event = new Event();
		$event->setStartDate('2026-01-01');
		$event->setEndDate($eventEnd);
		$em = $this->createStub($db . 'EventMapper');
		$em->method('find')->willReturn($event);
		$pm = $this->createStub($db . 'PresaleAccessMapper');
		$pm->method('deleteForChild')->willReturnCallback(function (int $id) { $this->cleared[] = 'presale' . $id; });
		$mm = $this->createStub($db . 'MembershipVerificationMapper');
		$mm->method('deleteForChild')->willReturnCallback(function (int $id) { $this->cleared[] = 'member' . $id; });
		$config = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => $d);
		$audit = $this->createStub(\OCA\Leiterrunde\Service\AuditService::class);
		$sysConfig = $this->createStub(\OCP\IConfig::class);
		$sysConfig->method('getSystemValueString')->willReturn('nc-test-secret');
		$families = new FamilyService($gm, $cm, $rm, $pm, $mm, $config, $this->createStub(\OCA\Leiterrunde\Service\SettingsService::class), $audit,
			$this->createStub(\OCP\Mail\IMailer::class), $this->createStub(\Psr\Log\LoggerInterface::class), $sysConfig, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChangeLog::class));
		return new ChildService($cm, $gm, $rm, $pm, $mm, $em, $families, $audit, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\KioskService::class));
	}

	protected function setUp(): void {
		foreach ([1 => true, 2 => true, 3 => false] as $id => $consent) {
			$g = new Guardian();
			$g->setId($id);
			$g->setName('Elternteil ' . $id);
			$g->setConsent($consent);
			$g->setPurgeAfter(self::NOW + 1000);
			$g->applyEmergencyContacts([['name' => 'Oma ' . $id, 'phone' => '0170 ' . $id]]);
			$this->guardians[$id] = $g;
		}
		foreach ([7 => ['Emma', 1], 8 => ['Tom', 1], 9 => ['Emma', 2]] as $id => [$first, $gid]) {
			$c = new Child();
			$c->setId($id);
			$c->setGuardianId($gid);
			$c->setFirstName($first);
			$c->setLastName('Muster');
			$c->setBirthdate('2016-05-01');
			$c->setNameNorm(FamilyService::normalizeName($first, 'Muster'));
			$this->children[$id] = $c;
		}
		foreach (['active', 'cancelled'] as $i => $status) {
			$r = new Registration();
			$r->setId($i + 1);
			$r->setEventId(3);
			$r->setChildId(8);
			$r->setGuardianId(1);
			$r->setName('Tom Muster');
			$r->setStatus($status);
			$r->setPaymentRef('EVT3-' . $i);
			$r->setUpdatedAt(5);
			$this->regs[] = $r;
		}
	}

	private function refused(callable $fn): string {
		try {
			$fn();
		} catch (ApiException $e) {
			return $e->getMessage();
		}
		$this->fail('expected ApiException');
	}

	public function testUpdateKeepsLookupAndRegistrationNamesInStep(): void {
		$this->regs[1]->setName('Tommy');
		$c = $this->service()->update(8, ' Tomás ', 'Beispiel', '2015-04-30', self::NOW);
		$this->assertSame(['Tomás', 'Beispiel', '2015-04-30', 'tomasbeispiel'], [$c->getFirstName(), $c->getLastName(), $c->getBirthdate(), $c->getNameNorm()]);
		$this->assertSame(['Tomás Beispiel', 'Tommy'], array_map(static fn ($r) => $r->getName(), $this->regs));
	}

	public function testUpdateRefusesInvalidDataAndDuplicates(): void {
		$this->refused(fn () => $this->service()->update(8, '', 'Muster', '2016-05-01'));
		$this->refused(fn () => $this->service()->update(8, 'Tom', 'Muster', '2016-02-31'));
		$this->assertStringContainsString('already has a child', $this->refused(fn () => $this->service()->update(8, 'Emma', 'Muster', '2016-05-01')));
	}

	public function testConsentOfTheNewFamilyDoesNotExtendAChildStoredWithoutIt(): void {
		$this->guardians[1]->setConsent(false);
		$this->service()->move(8, 2, self::NOW);
		$this->assertSame(strtotime('2027-08-01') + 90 * 86400, $this->children[8]->getPurgeAfter());
	}

	public function testMoveTakesRegistrationsAlong(): void {
		$this->service()->move(8, 2, self::NOW);
		$this->assertSame(2, $this->children[8]->getGuardianId());
		foreach ($this->regs as $r) {
			$this->assertSame([2, 8, 5], [$r->getGuardianId(), $r->getChildId(), $r->getUpdatedAt()]);
		}
		$this->assertSame(['active', 'EVT3-0'], [$this->regs[0]->getStatus(), $this->regs[0]->getPaymentRef()]);
		$this->assertSame([], $this->cleared, 'membership and pre-sale access stay');
		$this->assertSame($this->children[8]->getPurgeAfter(), $this->guardians[2]->getPurgeAfter());
	}

	public function testMoveWithoutConsentKeepsDataOnlyForTheEvent(): void {
		$this->service()->move(8, 3, self::NOW);
		$this->assertSame(strtotime('2027-08-01') + 90 * 86400, $this->children[8]->getPurgeAfter());
	}

	public function testMoveRefusesSameFamilyAndDuplicates(): void {
		$this->assertStringContainsString('already belongs', $this->refused(fn () => $this->service()->move(8, 1)));
		$this->assertStringContainsString('already has a child', $this->refused(fn () => $this->service()->move(7, 2)));
		$this->assertSame(1, $this->children[7]->getGuardianId());
	}

	public function testSplitCreatesFamilyWithEmergencyContacts(): void {
		$g = $this->service()->split(8, ['name' => 'Kim Beispiel', 'email' => 'kim@example.org'], true, self::NOW);
		$this->assertSame(['Kim Beispiel', 'kim@example.org', 'Familie Muster', true], [$g->getName(), $g->getEmail(), $g->getFamilyName(), $g->getConsent()]);
		$this->assertSame([['name' => 'Oma 1', 'phone' => '0170 1']], $g->emergencyContacts());
		$this->assertSame([99, 99], [$this->children[8]->getGuardianId(), $this->regs[0]->getGuardianId()]);
		$this->assertSame(1, $this->children[7]->getGuardianId(), 'siblings stay');
		$this->refused(fn () => $this->service()->split(7, ['name' => ''], true));
		$this->assertSame(1, $this->children[7]->getGuardianId());
	}

	public function testDeleteNeedsCancelledOrPastRegistrations(): void {
		$this->assertStringContainsString('still registered', $this->refused(fn () => $this->service()->delete(8, self::NOW)));
		$this->assertSame('Tom Muster', $this->regs[0]->getName());
		$this->service('2026-12-01')->delete(8, self::NOW);
		$this->assertArrayNotHasKey(8, $this->children);
		$this->assertSame(['presale8', 'member8'], $this->cleared);
		$this->assertSame([FamilyService::ANONYMIZED_NAME, null, 'EVT3-0'], [$this->regs[0]->getName(), $this->regs[0]->getChildId(), $this->regs[0]->getPaymentRef()]);
	}
}
