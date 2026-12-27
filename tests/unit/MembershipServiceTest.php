<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use PHPUnit\Framework\TestCase;

class MembershipServiceTest extends TestCase {
	private function service(array $deps = []): MembershipService {
		$deps += [
			'mapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class),
			'config' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class),
			'audit' => $this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			'approval' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class),
		];
		return new MembershipService($deps['mapper'], $deps['config'], $deps['audit'], $deps['approval'],
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class));
	}

	private function configWithGroups(array $groups, string $recheck = '12'): \PHPUnit\Framework\MockObject\MockObject {
		$config = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => match ($k) {
			'membership_groups' => implode("\n", $groups),
			'membership_recheck_months' => $recheck,
			default => $d,
		});
		return $config;
	}

	private function row(string $status, int $childId = 7): MembershipVerification {
		$m = new MembershipVerification();
		$m->setId(5);
		$m->setChildId($childId);
		$m->setGroupName('Stamm A');
		$m->setStatus($status);
		$m->setClaimedAt(1700000000);
		return $m;
	}

	public function testGroupsParsingTrimsDeduplicatesAndLimits(): void {
		$config = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => $k === 'membership_groups'
			? "Stamm A\n\n Stamm B \nStamm A\n" . str_repeat("x\n", 100) : $d);
		$svc = $this->service(['config' => $config]);
		$groups = $svc->groups();
		$this->assertSame('Stamm A', $groups[0]);
		$this->assertSame('Stamm B', $groups[1]);
		$this->assertLessThanOrEqual(MembershipService::MAX_GROUPS, count($groups));
	}

	public function testClaimRejectsUnknownGroup(): void {
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->expects($this->never())->method('insert');
		$svc = $this->service(['mapper' => $mapper, 'config' => $this->configWithGroups(['Stamm A'])]);
		$this->assertSame('invalid_group', $svc->claim(7, 'Stamm B'));
		$this->assertSame('invalid_group', $svc->claim(7, ''));
		$this->assertSame('invalid_group', $svc->claim(7, str_repeat('x', 300)));
	}

	public function testClaimCreatesPendingRow(): void {
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('findForChild')->with(7)->willReturn(null);
		$mapper->expects($this->once())->method('insert')->willReturnCallback(static function (MembershipVerification $m) {
			$m->setId(5);
			return $m;
		});
		$svc = $this->service(['mapper' => $mapper, 'config' => $this->configWithGroups(['Stamm A'])]);
		$this->assertSame('pending', $svc->claim(7, 'Stamm A'));
	}

	public function testClaimOnVerifiedRowKeepsVerified(): void {
		$row = $this->row(MembershipVerification::STATUS_VERIFIED);
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('findForChild')->willReturn($row);
		$mapper->expects($this->never())->method('insert');
		$svc = $this->service(['mapper' => $mapper, 'config' => $this->configWithGroups(['Stamm A'])]);
		$this->assertSame('verified', $svc->claim(7, 'Stamm A'));
		$this->assertSame(MembershipVerification::STATUS_VERIFIED, $row->getStatus());
	}

	public function testClaimAfterRejectionReturnsToPending(): void {
		$row = $this->row(MembershipVerification::STATUS_REJECTED);
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('findForChild')->willReturn($row);
		$mapper->expects($this->once())->method('update')->willReturnCallback(static fn ($m) => $m);
		$svc = $this->service(['mapper' => $mapper, 'config' => $this->configWithGroups(['Stamm A', 'Stamm B'])]);
		$this->assertSame('pending', $svc->claim(7, 'Stamm B'));
		$this->assertSame(MembershipVerification::STATUS_PENDING, $row->getStatus());
		$this->assertSame('Stamm B', $row->getGroupName());
	}

	public function testVerifyActivatesPendingRegistrationsGlobally(): void {
		$row = $this->row(MembershipVerification::STATUS_PENDING);
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('update')->willReturnCallback(static fn ($m) => $m);
		$approval = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class);
		$approval->expects($this->once())->method('activatePendingForChildGlobal')->with(7);
		$svc = $this->service(['mapper' => $mapper, 'approval' => $approval]);
		$result = $svc->verify($row, 'admin1', 1700000100);
		$this->assertSame(MembershipVerification::STATUS_VERIFIED, $result->getStatus());
		$this->assertSame('admin1', $result->getVerifiedBy());
		$this->assertSame(1700000100, $result->getConfirmedAt());
	}

	public function testRejectRequiresPending(): void {
		$svc = $this->service(['mapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class)]);
		$this->expectException(ApiException::class);
		$svc->reject($this->row(MembershipVerification::STATUS_VERIFIED), 'admin1');
	}

	public function testRevokeRequiresVerified(): void {
		$svc = $this->service(['mapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class)]);
		$this->expectException(ApiException::class);
		$svc->revoke($this->row(MembershipVerification::STATUS_PENDING), 'admin1');
	}

	public function testRevokeSetsState(): void {
		$row = $this->row(MembershipVerification::STATUS_VERIFIED);
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('update')->willReturnCallback(static fn ($m) => $m);
		$svc = $this->service(['mapper' => $mapper]);
		$result = $svc->revoke($row, 'admin1', 1700000200);
		$this->assertSame(MembershipVerification::STATUS_REVOKED, $result->getStatus());
		$this->assertSame('admin1', $result->getRevokedBy());
	}

	public function testRecheckDueOnlyAfterInterval(): void {
		$config = $this->configWithGroups(['Stamm A'], '12');
		$svc = $this->service(['config' => $config]);
		$row = $this->row(MembershipVerification::STATUS_VERIFIED);
		$row->setConfirmedAt(strtotime('2027-01-15'));
		$this->assertFalse($svc->recheckDue($row, strtotime('2027-06-01')));
		$this->assertTrue($svc->recheckDue($row, strtotime('2028-02-01')));
		$row->setStatus(MembershipVerification::STATUS_PENDING);
		$this->assertFalse($svc->recheckDue($row, strtotime('2028-02-01')));
	}

	public function testConfirmResetsRecheckTimer(): void {
		$row = $this->row(MembershipVerification::STATUS_VERIFIED);
		$row->setConfirmedAt(strtotime('2027-01-15'));
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('update')->willReturnCallback(static fn ($m) => $m);
		$svc = $this->service(['mapper' => $mapper, 'config' => $this->configWithGroups(['Stamm A'], '12')]);
		$now = strtotime('2028-02-01');
		$this->assertTrue($svc->recheckDue($row, $now));
		$svc->confirm($row, 'admin1', $now);
		$this->assertFalse($svc->recheckDue($row, $now));
	}

	public function testValidateGroupListRejectsTooManyAndTooLong(): void {
		MembershipService::validateGroupList("A\nB\n");
		$this->expectException(ApiException::class);
		MembershipService::validateGroupList(implode("\n", array_fill(0, MembershipService::MAX_GROUPS + 1, 'x')));
	}

	public function testIsVerified(): void {
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->method('findForChild')->willReturnCallback(fn (int $id) => $id === 7 ? $this->row(MembershipVerification::STATUS_VERIFIED) : null);
		$svc = $this->service(['mapper' => $mapper]);
		$this->assertTrue($svc->isVerified(7));
		$this->assertFalse($svc->isVerified(8));
	}
}
