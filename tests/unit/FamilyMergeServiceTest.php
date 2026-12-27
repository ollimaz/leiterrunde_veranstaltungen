<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyMergeService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService;
use PHPUnit\Framework\TestCase;

if (!interface_exists(\OCP\IDBConnection::class)) {
	eval('namespace OCP; interface IDBConnection { public function beginTransaction(): void; public function commit(): void; public function rollBack(): void; }');
}

/** Families, children and what hangs on them, kept in memory. */
class FamilyMergeServiceTest extends TestCase {
	private const NOW = 1798000000; // 2026-12-23
	private const SOON = self::NOW + 100 * 86400;

	/** @var array<string, array<int, object>> */
	private array $rows = [];
	private array $audit = [];
	private int $next = 100;

	protected function setUp(): void {
		$this->rows = ['g' => [], 'c' => [], 'r' => [], 'm' => [], 'p' => []];
		$this->audit = [];
	}

	private function mapper(string $class, string $t): object {
		$m = $this->createStub('OCA\\LeiterrundeVeranstaltungen\\Db\\' . $class);
		$m->method('find')->willReturnCallback(fn (int $id) => $this->rows[$t][$id] ?? throw new \RuntimeException('not found'));
		$m->method('insert')->willReturnCallback(function ($e) use ($t) { $e->setId($this->next++); return $this->rows[$t][$e->getId()] = $e; });
		$m->method('update')->willReturnArgument(0);
		$m->method('delete')->willReturnCallback(function ($e) use ($t) { unset($this->rows[$t][$e->getId()]); return $e; });
		return $m;
	}

	private function where(string $t, string $getter, mixed $v): array {
		return array_values(array_filter($this->rows[$t], static fn ($e) => $e->$getter() === $v));
	}

	/** @return array{0: FamilyMergeService, 1: FamilyService} */
	private function services(): array {
		$g = $this->mapper('GuardianMapper', 'g');
		$g->method('findWithEmail')->willReturnCallback(fn () => array_values($this->rows['g']));
		$g->method('findAllByEmail')->willReturnCallback(fn (string $m) => array_values(array_filter($this->rows['g'], static fn ($e) => strcasecmp((string)$e->getEmail(), $m) === 0)));
		$c = $this->mapper('ChildMapper', 'c');
		$c->method('findForGuardian')->willReturnCallback(fn (int $id) => $this->where('c', 'getGuardianId', $id));
		$r = $this->mapper('RegistrationMapper', 'r');
		$r->method('findForChild')->willReturnCallback(fn (int $id) => $this->where('r', 'getChildId', $id));
		$r->method('findForGuardian')->willReturnCallback(fn (int $id) => $this->where('r', 'getGuardianId', $id));
		$m = $this->mapper('MembershipVerificationMapper', 'm');
		$m->method('findForChild')->willReturnCallback(fn (int $id) => $this->where('m', 'getChildId', $id)[0] ?? null);
		$m->method('share')->willReturnCallback(function (MembershipVerification $row, int $child): void {
			$this->rows['m'] = array_filter($this->rows['m'], static fn ($e) => $e->getChildId() !== $child);
			$row->setChildId($child);
		});
		$p = $this->mapper('PresaleAccessMapper', 'p');
		$p->method('findForChild')->willReturnCallback(fn (int $id) => $this->where('p', 'getChildId', $id));
		$p->method('findPair')->willReturnCallback(fn (int $e, int $id) => array_values(array_filter($this->where('p', 'getChildId', $id), static fn ($a) => $a->getEventId() === $e))[0] ?? null);
		foreach (['m' => $m, 'p' => $p] as $t => $x) {
			$x->method('deleteForChild')->willReturnCallback(function (int $id) use ($t): void { $this->rows[$t] = array_filter($this->rows[$t], static fn ($e) => $e->getChildId() !== $id); });
		}
		$event = new Event();
		$event->setStartDate('2027-05-14');
		$event->setEndDate('2027-05-17');
		$e = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$e->method('find')->willReturn($event);
		$config = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => $d);
		$audit = $this->createStub(\OCA\Leiterrunde\Service\AuditService::class);
		$audit->method('diff')->willReturnCallback(function (...$a): void { $this->audit[] = $a; });
		$log = $this->createStub(\Psr\Log\LoggerInterface::class);
		$settings = $this->createStub(\OCA\Leiterrunde\Service\SettingsService::class);
		$settings->method('get')->willReturn('secret');
		$sysConfig = $this->createStub(\OCP\IConfig::class);
		$sysConfig->method('getSystemValueString')->willReturn('nc-test-secret');
		$f = new FamilyService($g, $c, $r, $p, $m, $config, $settings, $audit, $this->createStub(\OCP\Mail\IMailer::class), $log, $sysConfig, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChangeLog::class));
		return [new FamilyMergeService($g, $c, $r, $e, $f, $audit, $this->createStub(\OCP\IDBConnection::class), $log), $f];
	}

	private function family(int $id, array $o = []): Guardian {
		$o += ['name' => 'Max Muster', 'email' => 'max@example.org', 'street' => 'Musterstr.', 'no' => '5 a', 'zip' => '44575', 'consent' => true, 'purge' => self::SOON, 'mobile' => '0170 1', 'phone' => null];
		$g = new Guardian();
		$g->setId($id);
		$g->setName($o['name']);
		$g->setEmail($o['email']);
		$g->setStreet($o['street']);
		$g->setHouseNumber($o['no']);
		$g->setZip($o['zip']);
		$g->setMobile($o['mobile']);
		$g->setPhone($o['phone']);
		$g->setConsent($o['consent']);
		$g->setPurgeAfter($o['purge']);
		$g->setLastUsedAt($id);
		return $this->rows['g'][$id] = $g;
	}

	private function child(int $id, int $family, string $first, ?int $purge = self::SOON): Child {
		$c = new Child();
		$c->setId($id);
		$c->setGuardianId($family);
		$c->setFirstName($first);
		$c->setLastName('Muster');
		$c->setBirthdate('2016-05-01');
		$c->setNameNorm(FamilyService::normalizeName($first, 'Muster'));
		$c->setPurgeAfter($purge);
		return $this->rows['c'][$id] = $c;
	}

	private function reg(int $id, int $child, int $family, string $status = 'active'): Registration {
		$r = new Registration();
		$r->setId($id);
		$r->setEventId(3);
		$r->setChildId($child);
		$r->setGuardianId($family);
		$r->setName('Emma Muster');
		$r->setStatus($status);
		$r->setUpdatedAt(5);
		return $this->rows['r'][$id] = $r;
	}

	private function register(array $o = [], ?int $now = null): array {
		[, $f] = $this->services();
		return $f->resolveFamily([
			'child' => ['first_name' => $o['child'] ?? 'Tom', 'last_name' => 'Muster', 'birthdate' => '2016-05-01'],
			'guardian' => ['name' => $o['name'] ?? 'Max Muster', 'email' => $o['email'] ?? 'MAX@example.org', 'mobile' => $o['mobile'] ?? '0170 1',
				'street' => $o['street'] ?? 'Musterstraße', 'house_number' => '5a', 'zip' => $o['zip'] ?? '44575',
				'emergency_contacts' => [['name' => 'Oma', 'phone' => '0170 9']]],
			'consent' => $o['consent'] ?? true,
		], '2027-05-17', $now ?? self::NOW, $o['booking'] ?? null);
	}

	public function testFamilyKey(): void {
		$key = fn (array $o): ?string => FamilyService::familyKey($this->family(1, $o));
		$this->assertSame($key([]), $key(['email' => ' MAX@example.org', 'name' => 'Anna  Muster', 'street' => 'Musterstraße 5a', 'no' => null, 'zip' => '44575 ']));
		$this->assertSame($key([]), $key(['name' => 'Muster, Max']));
		foreach ([['name' => 'Max Meier'], ['street' => 'Musterweg'], ['no' => '6'], ['zip' => '44577'], ['email' => 'anna@example.org']] as $o) {
			$this->assertNotSame($key([]), $key($o));
		}
		foreach (['email', 'street', 'zip'] as $k) {
			$this->assertNull($key([$k => null, 'no' => null]), $k);
		}
	}

	public function testNewChildJoinsTheKnownFamilyWithoutOverwritingIt(): void {
		$g = $this->family(1);
		$this->child(7, 1, 'Emma');
		$r = $this->register(['mobile' => '0171 2', 'name' => 'Anna Muster']);
		$this->assertSame([1, 1, false, null], [$r['guardian']->getId(), $r['child']->getGuardianId(), $r['email_match'], $r['merge_token']]);
		$this->assertCount(1, $this->rows['g']);
		$this->assertSame(['Max Muster', '0170 1', 'Musterstr.'], [$g->getName(), $g->getMobile(), $g->getStreet()]);
		$this->assertSame([['name' => 'Oma', 'phone' => '0170 9'], ['name' => 'Anna Muster', 'phone' => '0171 2']], $g->emergencyContacts());
		// The same child again uses the stored one.
		$this->assertSame($r['child']->getId(), $this->register()['child']->getId());
		$this->assertCount(2, $this->rows['c']);
	}

	public function testDifferentAddressStaysSeparate(): void {
		$this->family(1);
		$r = $this->register(['street' => 'Musterweg']);
		$this->assertNotSame(1, $r['guardian']->getId());
	}

	public function testConsentIsNeitherChangedNorStretched(): void {
		$g = $this->family(1);
		$child = $this->child(7, 1, 'Emma');
		$new = $this->register(['consent' => false]);
		$this->assertNotSame(1, $new['guardian']->getId(), 'without consent the data does not join a family that is kept for years');
		$this->assertFalse($new['guardian']->getConsent());
		$this->assertTrue($g->getConsent());
		// Second registration without consent, same event: joins the first one, same deadline.
		$again = $this->register(['consent' => false, 'child' => 'Pia'], self::NOW + 50);
		$this->assertSame($new['guardian']->getId(), $again['guardian']->getId());
		$this->assertSame($new['child']->getPurgeAfter(), $again['child']->getPurgeAfter());
		$this->assertSame(self::SOON, $child->getPurgeAfter());
	}

	public function testSiblingAddedToABookingWithoutConsentIsNotKeptLonger(): void {
		$this->family(1);
		$this->child(7, 1, 'Emma');
		$r = $this->register(['consent' => false, 'booking' => 1]);
		$this->assertSame(strtotime('2027-05-17') + 90 * 86400, $r['child']->getPurgeAfter());
	}

	public function testUpdateMergesCertainFamiliesOnce(): void {
		$a = $this->family(1);
		$this->family(2, ['street' => 'Musterstraße 5a', 'no' => null, 'mobile' => '0172 3']);
		$this->family(3, ['zip' => '99999']);
		$this->child(7, 1, 'Emma');
		$this->child(8, 2, 'Emma', self::SOON + 500);
		$this->child(9, 2, 'Tom');
		$regs = [$this->reg(1, 7, 1), $this->reg(2, 8, 2), $this->reg(3, 9, 2)];
		$m = new MembershipVerification();
		$m->setId(1);
		$m->setChildId(8);
		$m->setStatus('verified');
		$this->rows['m'][1] = $m;
		$p = new PresaleAccess();
		$p->setId(1);
		$p->setEventId(3);
		$p->setChildId(8);
		$p->setStatus(PresaleAccess::STATUS_ACTIVE);
		$this->rows['p'][1] = $p;

		$this->assertSame(['merged' => 1, 'skipped' => 0], $this->services()[0]->mergeCertain());
		$this->assertSame([1, 3], array_keys($this->rows['g']));
		$this->assertSame([7, 9], array_keys($this->rows['c']));
		$this->assertSame([[7, 1, 5], [7, 1, 5], [9, 1, 5]], array_map(static fn ($r) => [$r->getChildId(), $r->getGuardianId(), $r->getUpdatedAt()], $regs));
		$this->assertSame([7, 7], [$m->getChildId(), $p->getChildId()]);
		$this->assertSame([['name' => 'Max Muster', 'phone' => '0172 3']], $a->emergencyContacts());
		$log = array_values(array_filter($this->audit, static fn ($x) => isset($x[3]['merged_records'])))[0];
		$this->assertSame(['family' => 2, 'children' => [9], 'replaced' => [8 => 7], 'registrations' => [2, 3]], $log[3]['merged_records']);
		$this->assertSame(['merged' => 0, 'skipped' => 0], $this->services()[0]->mergeCertain());
	}

	public function testUpdateLeavesDifferentConsentAndRetentionAlone(): void {
		$this->family(1);
		$this->family(2, ['consent' => false]);
		$this->family(3, ['consent' => false]);
		$this->family(4, ['consent' => false]);
		$this->child(7, 1, 'Emma');
		$this->child(8, 2, 'Emma', self::SOON);
		$this->child(9, 3, 'Emma', self::SOON + 40 * 86400);
		$this->child(10, 4, 'Tom', self::SOON + 3600);
		$this->assertSame(['merged' => 1, 'skipped' => 2], $this->services()[0]->mergeCertain());
		$this->assertSame([1, 2, 3], array_keys($this->rows['g']));
		$this->assertSame(2, $this->rows['c'][10]->getGuardianId());
	}

	public function testMergeByHandWithoutCommonConsentShortens(): void {
		$this->family(1, ['purge' => self::NOW + 900 * 86400]);
		$this->family(2, ['consent' => false, 'street' => null]);
		$kept = $this->child(7, 1, 'Emma', self::NOW + 900 * 86400);
		$moved = $this->child(8, 2, 'Tom', self::NOW + 10 * 86400);
		$this->reg(1, 7, 1);
		$g = $this->services()[0]->merge(2, 1, self::NOW);
		$this->assertFalse($g->getConsent());
		$this->assertSame(strtotime('2027-05-17') + 90 * 86400, $kept->getPurgeAfter());
		$this->assertSame(self::NOW + 10 * 86400, $moved->getPurgeAfter());
		$this->assertSame($kept->getPurgeAfter(), $g->getPurgeAfter());
	}

	private function membership(int $id, int $child, string $status, ?string $number = null): MembershipVerification {
		$m = new MembershipVerification();
		$m->setId($id);
		$m->setChildId($child);
		$m->setStatus($status);
		$m->setMemberNumber($number);
		return $this->rows['m'][$id] = $m;
	}

	public function testMergeMisspelledChildKeepsBothRegistrations(): void {
		$this->family(1);
		$keep = $this->child(7, 1, 'Emma');
		$this->child(8, 1, 'Ema', self::SOON + 86400);
		$this->reg(1, 8, 1, 'pending')->setName('Ema Muster');
		$this->reg(2, 7, 1);
		$other = $this->reg(3, 8, 1);
		$other->setName('Emmi');
		$other->setEventId(4);
		$paid = $this->rows['r'][1];
		$paid->setPaymentState('paid');
		$paid->setPaymentRef('EVT3-1');
		$paid->setTicketId('sibling');
		$paid->setObligationId(12);
		$this->membership(1, 8, MembershipVerification::STATUS_VERIFIED, '1024');
		$this->membership(2, 7, MembershipVerification::STATUS_PENDING, '1042');
		$access = new PresaleAccess();
		$access->setId(1);
		$access->setEventId(3);
		$access->setChildId(8);
		$this->rows['p'][1] = $access;

		$this->assertSame($keep, $this->services()[0]->mergeChildren(8, 7));
		$this->assertSame([7], array_keys($this->rows['c']));
		$this->assertSame(['Emma', self::SOON + 86400], [$keep->getFirstName(), $keep->getPurgeAfter()]);
		$this->assertSame([7, 7, 7], array_values(array_map(static fn ($r) => $r->getChildId(), $this->rows['r'])));
		$this->assertSame(['Emma Muster', 'Emma Muster', 'Emmi'], array_values(array_map(static fn ($r) => $r->getName(), $this->rows['r'])));
		$this->assertSame(['pending', 'paid', 'EVT3-1', 'sibling', 12], [$paid->getStatus(), $paid->getPaymentState(), $paid->getPaymentRef(), $paid->getTicketId(), $paid->getObligationId()]);
		$this->assertSame(['1024'], array_values(array_map(static fn ($m) => $m->getMemberNumber(), $this->rows['m'])));
		$this->assertSame(7, $access->getChildId());
		$this->assertSame([1 => [2], 2 => [1]], RegistrationDetailsService::doubles(array_values($this->rows['r']), $this->rows['c']));
		$this->assertContains(['child', 7, null, ['merged_records' => ['child' => 8, 'registrations' => [1, 3]]]], $this->audit);
	}

	public function testMergeChildrenPrefersAMembershipWithNumber(): void {
		$this->family(1);
		$this->child(7, 1, 'Emma');
		$this->child(8, 1, 'Ema');
		$this->membership(1, 8, MembershipVerification::STATUS_PENDING, '1024');
		$this->membership(2, 7, MembershipVerification::STATUS_PENDING);
		$this->services()[0]->mergeChildren(8, 7);
		$this->assertSame(['1024'], array_values(array_map(static fn ($m) => $m->getMemberNumber(), $this->rows['m'])));
	}

	public function testMergeChildrenRefusesItselfAndOtherFamilies(): void {
		$this->family(1);
		$this->family(2);
		$this->child(7, 1, 'Emma');
		$this->child(8, 2, 'Ema');
		foreach ([[7, 7], [8, 7]] as [$from, $into]) {
			try {
				$this->services()[0]->mergeChildren($from, $into);
				$this->fail('expected ApiException');
			} catch (\OCA\Leiterrunde\Exception\ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
		}
		$this->assertSame([7, 8], array_keys($this->rows['c']));
	}

	public function testPossibleDoubles(): void {
		$g = [$this->family(1), $this->family(2, ['street' => 'Anders']), $this->family(3, ['email' => 'oma@example.org']), $this->family(4, ['email' => null])];
		$c = [1 => [$this->child(7, 1, 'Emma')], 3 => [$this->child(8, 3, 'Emma')], 4 => [$this->child(9, 4, 'Tom')]];
		$this->assertSame([1 => [2, 3], 2 => [1], 3 => [1]], FamilyMergeService::possibleDoubles($g, $c));
	}

	public function testDoubleRegistrations(): void {
		$children = [7 => $this->child(7, 1, 'Emma'), 8 => $this->child(8, 2, 'Emma'), 9 => $this->child(9, 1, 'Tom')];
		$regs = [$this->reg(3, 8, 2), $this->reg(1, 7, 1), $this->reg(2, 9, 1), $this->reg(4, 7, 1, 'cancelled')];
		$other = $this->reg(5, 7, 1);
		$other->setEventId(4);
		$this->assertSame([1 => [3], 3 => [1]], RegistrationDetailsService::doubles([...$regs, $other], $children));
	}
}
