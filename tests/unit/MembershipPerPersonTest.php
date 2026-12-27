<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Migration\MergeDoubleMemberships;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use PHPUnit\Framework\TestCase;

/** One membership per person, however many families the person is stored in. */
class MembershipPerPersonTest extends TestCase {
	private const PENDING = MembershipVerification::STATUS_PENDING;
	private const VERIFIED = MembershipVerification::STATUS_VERIFIED;

	/** @var array<int, Child> */
	private array $children = [];
	/** @var array<int, Guardian> */
	private array $guardians = [];
	/** @var array<int, MembershipVerification> */
	private array $rows = [];
	/** @var int[] */
	private array $activated = [];
	/** @var int[] */
	private array $rejected = [];
	private MembershipService $service;

	protected function setUp(): void {
		$children = $this->createStub(ChildMapper::class);
		$children->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($this->children, array_flip($ids))));
		$children->method('findByLookup')->willReturnCallback(fn ($n, $b) => array_values(array_filter($this->children,
			static fn (Child $c) => $c->getNameNorm() === $n && $c->getBirthdate() === $b)));
		$guardians = $this->createStub(GuardianMapper::class);
		$guardians->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($this->guardians, array_flip($ids))));

		$mapper = $this->createStub(MembershipVerificationMapper::class);
		$linked = fn (int $id) => array_keys(array_filter($this->children, static fn (Child $c) => $c->getMembershipId() === $id));
		$for = function (int $childId): ?MembershipVerification {
			foreach ($this->rows as $m) {
				if ($m->getChildId() === $childId || $m->getId() === $this->children[$childId]->getMembershipId()) {
					return $m;
				}
			}
			return null;
		};
		$mapper->method('findForChild')->willReturnCallback($for);
		$mapper->method('findForChildren')->willReturnCallback(fn (array $ids) => array_filter(array_combine($ids, array_map($for, $ids))));
		$mapper->method('linkedChildren')->willReturnCallback($linked);
		$mapper->method('findOpen')->willReturnCallback(fn () => array_values(array_filter($this->rows, static fn ($m) => in_array($m->getStatus(), [self::PENDING, self::VERIFIED], true))));
		$mapper->method('insert')->willReturnCallback(function (MembershipVerification $m) {
			$m->setId(count($this->rows) + 1);
			return $this->rows[$m->getId()] = $m;
		});
		$mapper->method('update')->willReturnArgument(0);
		$mapper->method('share')->willReturnCallback(function (MembershipVerification $m, int $id): void { $this->children[$id]->setMembershipId($m->getId()); });
		$mapper->method('absorb')->willReturnCallback(function (MembershipVerification $from, MembershipVerification $into) use ($linked): void {
			foreach ([$from->getChildId(), ...$linked($from->getId())] as $id) {
				$this->children[$id]->setMembershipId($into->getId());
			}
			unset($this->rows[$from->getId()]);
		});
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => $k === 'membership_groups' ? "KLJB\nPfadfinder" : $d);
		$approval = $this->createStub(RegistrationApprovalService::class);
		$approval->method('activatePendingForChildGlobal')->willReturnCallback(function (int $id): array { $this->activated[] = $id; return []; });
		$approval->method('membershipRejected')->willReturnCallback(function (int $id): void { $this->rejected[] = $id; });
		$this->service = new MembershipService($mapper, $config, $this->createStub(AuditService::class), $approval, $children, $guardians);
	}

	/** A child in a family of its own. */
	private function child(int $id, string $email, string $first = 'Emma', string $birthdate = '2014-03-02'): void {
		$g = new Guardian();
		$g->setId($id + 100);
		$g->setEmail($email);
		$this->guardians[$id + 100] = $g;
		$c = new Child();
		$c->setId($id);
		$c->setGuardianId($id + 100);
		$c->setNameNorm(FamilyService::normalizeName($first, 'Muster'));
		$c->setBirthdate($birthdate);
		$this->children[$id] = $c;
	}

	private function row(int $id, int $child, string $status, ?string $number = null, ?string $by = 'olli', string $group = 'KLJB'): MembershipVerification {
		$m = new MembershipVerification();
		$m->setId($id);
		$m->setChildId($child);
		$m->setStatus($status);
		$m->setGroupName($group);
		$m->setMemberNumber($number);
		$m->setVerifiedBy($status === self::VERIFIED ? $by : null);
		return $this->rows[$id] = $m;
	}

	public function testSecondEventDoesNotAskTwice(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'Mama@example.org ');
		$this->child(3, 'papa@example.org');
		$this->assertSame('pending', $this->service->claim(1, 'KLJB', 'sync', null, '0815'));
		$this->assertSame('pending', $this->service->claim(2, 'KLJB', 'sync', null, ''));
		$this->assertSame('pending', $this->service->claim(3, 'KLJB', 'sync', null, '815'), 'same number, other parent');
		$this->assertCount(1, $this->rows);
		$this->assertSame('815', $this->rows[1]->getMemberNumber());

		$this->service->verify($this->rows[1], 'olli');
		$this->assertCount(1, $this->rows);
		$this->assertSame([1, 2, 3], $this->activated, 'the registrations of all events are confirmed');
		$this->assertTrue($this->service->isVerified(3));
	}

	public function testRejectReachesAllRegistrations(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'mama@example.org');
		$this->service->claim(1, 'KLJB');
		$this->service->claim(2, 'KLJB');
		$this->service->reject($this->rows[1], 'olli');
		$this->assertSame([1, 2], $this->rejected);
	}

	public function testConfirmedMemberIsRecognised(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'mama@example.org');
		$this->row(1, 1, self::VERIFIED);
		$this->assertSame('verified', $this->service->claim(2, 'KLJB'));
		$this->assertSame([2], $this->activated);
		$this->assertCount(1, $this->rows);
	}

	public function testNameAndBirthdateAloneGrantNothing(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'fremd@example.org');
		$this->child(3, 'mama@example.org', 'Emil');
		$this->child(4, 'mama@example.org', 'Emma', '2015-03-02');
		$this->child(5, '');
		$this->row(1, 1, self::VERIFIED, '7');
		foreach ([2, 3, 4, 5] as $id) {
			$this->assertSame('pending', $this->service->claim($id, 'KLJB', 'sync', null, '8' . $id), (string)$id);
		}
		$this->assertSame('pending', $this->service->claim(2, 'Pfadfinder', 'sync', null, '7'), 'a number counts within its association');
		$this->assertCount(5, $this->rows);
		$this->assertSame([], $this->activated);
		$children = $this->children;
		$this->assertSame([1, 2, 5], array_keys(MembershipService::possibleDoubles(array_values($this->rows), $children)));

		$kept = $this->service->verify($this->rows[2], 'olli');
		$this->assertSame(1, $kept->getId(), 'verified by a human: still one member');
		$this->assertSame([1, 3, 4, 5], array_keys($this->rows));
		$this->assertTrue($this->service->isVerified(2));
	}

	public function testDecisionAgainstARecordStays(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'mama@example.org');
		$this->row(1, 1, self::VERIFIED);
		$this->row(2, 2, MembershipVerification::STATUS_REVOKED);
		$this->assertSame('pending', $this->service->claim(2, 'KLJB'));
		$this->assertSame([], $this->activated);
	}

	public function testMemberListConfirmsTheOpenClaim(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'mama@example.org');
		$this->service->claim(1, 'KLJB', 'sync', null, '9');
		$this->service->verifyByList(2, '123');
		$this->assertCount(1, $this->rows);
		$this->assertSame([self::VERIFIED, '123'], [$this->rows[1]->getStatus(), $this->rows[1]->getMemberNumber()]);
		$this->assertSame([1, 2], $this->activated);
	}

	public function testMigrationMergesDoubles(): void {
		foreach (['mama@example.org', 'papa@example.org', 'mama@example.org', 'oma@example.org', 'mama@example.org'] as $i => $email) {
			$this->child($i + 1, $email);
		}
		$this->child(6, 'x@example.org', 'Ben');
		$this->child(7, 'x@example.org', 'Ben');
		$this->row(1, 1, self::VERIFIED, null, MembershipVerification::VERIFIED_BY_LIST);
		$this->row(2, 2, self::VERIFIED, '7');
		$this->row(3, 3, self::PENDING);
		$this->row(4, 4, self::PENDING);
		$this->row(5, 5, MembershipVerification::STATUS_REJECTED);
		$this->row(6, 6, self::PENDING);
		$this->row(7, 7, self::PENDING, '12');

		$this->assertSame(['merged' => 3, 'confirmed' => [3], 'failed' => []], $this->service->mergeDoubles());
		$this->assertSame([2, 4, 5, 6], array_keys($this->rows), 'uncertain claim and rejection stay');
		$this->assertSame('12', $this->rows[6]->getMemberNumber());
		$this->assertTrue($this->service->isVerified(1));
		$this->assertTrue($this->service->isVerified(3));
		$this->assertSame([], $this->activated, 'the background job confirms the registrations');
		$this->assertSame(['merged' => 0, 'confirmed' => [], 'failed' => []], $this->service->mergeDoubles());
	}

	public function testMigrationLeavesTheRegistrationsToTheJob(): void {
		$this->child(1, 'mama@example.org');
		$this->child(2, 'mama@example.org');
		$this->row(1, 1, self::VERIFIED);
		$this->row(2, 2, self::PENDING);
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturn('[9]');
		$config->expects($this->once())->method('set')->with(MergeDoubleMemberships::CONFIRMED, '[9,2]');
		(new MergeDoubleMemberships($this->service, $config))->run($this->createStub(\OCP\Migration\IOutput::class));
	}
}
