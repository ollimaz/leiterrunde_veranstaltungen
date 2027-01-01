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
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\RegistrationSyncService;
use PHPUnit\Framework\TestCase;

class SyncActionsTest extends TestCase {
	private function families(): \PHPUnit\Framework\MockObject\MockObject {
		$families = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
		$families->method('sameFamily')->willReturnCallback(static fn (?int $guardianId, mixed $data, array $child) => [
			'guardians' => array_values(array_filter([$guardianId])), 'children' => array_values(array_filter([$child['child_id'] ?? null])),
		]);
		return $families;
	}

	private function service(array $deps = []): RegistrationSyncService {
		$deps += [
			'eventMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			'regMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class),
			'accessMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			'membershipMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class),
			'memberships' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::class),
			'flyers' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\Sync\FlyerSyncService::class),
			'memberList' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MemberListService::class),
			'modules' => $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class),
			'profiles' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyProfileService::class),
			'families' => $this->families(),
		];
		$deps += [
			'approval' => new RegistrationApprovalService(
				$deps['regMapper'], $deps['eventMapper'], $deps['accessMapper'], $deps['membershipMapper'], $deps['modules'],
				$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
				$this->createStub(\Psr\Log\LoggerInterface::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class),
			),
		];
		return new RegistrationSyncService(
			$deps['eventMapper'], $deps['regMapper'], $deps['modules'], $deps['families'], $deps['approval'], $deps['memberships'], $deps['flyers'], $deps['memberList'], $deps['profiles'],
			$deps['events'] ?? $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService::class),
			$deps['notify'] ?? $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService::class),
			$deps['consents'] ?? $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ConsentService::class),
		);
	}

	private function event(bool $presale = false): Event {
		$e = new Event();
		$e->setId(3);
		$e->setTitle('Zeltlager');
		$e->setStartDate('2027-07-01');
		if ($presale) {
			$e->setPresaleEnabled(true);
			$e->setPresaleUntil(date('Y-m-d', time() + 86400));
			$e->setVerificationValidDays(30);
		}
		return $e;
	}

	public function testFamilyLookupAction(): void {
		$fam = $this->families();
		$fam->expects($this->once())->method('lookup')
			->with('Emma', 'Mustermann', '2014-03-02')
			->willReturn(['found' => false]);
		$svc = $this->service(['families' => $fam]);
		$this->assertSame(['found' => false], $svc->handleV2([
			'action' => 'family_lookup',
			'lookup' => ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02'],
		]));
	}

	public function testGuardianVerifyAction(): void {
		$fam = $this->families();
		$fam->method('verifyMergeToken')->willReturn(
			['child_id' => 7, 'provisional_guardian_id' => 9, 'existing_guardian_id' => 2]
		);
		$fam->expects($this->once())->method('mergeGuardians')->with(7, 9, 2)
			->willReturn(['verified' => true, 'guardian_id' => 2, 'child_id' => 7]);
		$svc = $this->service(['families' => $fam]);
		$r = $svc->handleV2(['action' => 'guardian_verify', 'verify' => ['merge_token' => 'tok']]);
		$this->assertTrue($r['verified']);
		$this->assertSame(2, $r['guardian_id']);
	}

	public function testGuardianVerifyBadToken(): void {
		$fam = $this->families();
		$fam->method('verifyMergeToken')->willReturn(null);
		$svc = $this->service(['families' => $fam]);
		$this->expectException(ApiException::class);
		$svc->handleV2(['action' => 'guardian_verify', 'verify' => ['merge_token' => 'bad']]);
	}

	public function testRegistrationLinksFamilyOnCreate(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$fam = $this->families();
		$fam->expects($this->once())->method('resolveFamily')
			->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam, 'modules' => $modules]);
		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => [
				'id' => 'wp-1', 'event_id' => 'evt3', 'name' => 'Emma M.',
				'child' => ['first_name' => 'Emma', 'last_name' => 'M', 'birthdate' => '2014-03-02'],
				'guardian' => ['name' => 'Max M'],
			],
		]);
		$this->assertSame(88, $r['registration_id']);
		$this->assertSame(7, $r['child_id']);
		$this->assertSame(2, $r['guardian_id']);
	}

	public function testRegistrationResyncDoesNotRelink(): void {
		$existing = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
		$existing->setId(88);
		$existing->setChildId(7);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn($existing);
		$rm->method('update')->willReturnCallback(fn ($r) => $r);
		$fam = $this->families();
		$fam->expects($this->never())->method('resolveFamily');
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam, 'modules' => $modules]);
		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3', 'status' => 'active'],
		]);
		$this->assertSame(88, $r['registration_id']);
		$this->assertSame(7, $r['child_id']);
	}


	public function testFamilyVerifyReportsPresaleAccessForTokenChild(): void {
		$access = new PresaleAccess();
		$access->setEventId(3);
		$access->setChildId(7);
		$access->setExpiresAt(time() + 3600);

		$fam = $this->families();
		$fam->method('verifyLookupChallenge')->with('challenge-token', 'ABCD2345')->willReturn(['child_id' => 7, 'guardian_id' => 2]);
		$fam->method('issueLookupToken')->with(7, 2)->willReturn('lookup-token');
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->with('evt3')->willReturn($this->event(true));
		$am = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$am->method('findActive')->willReturn($access);
		$svc = $this->service(['families' => $fam, 'eventMapper' => $em, 'accessMapper' => $am]);

		$r = $svc->handleV2([
			'action' => 'family_verify',
			'verify' => ['challenge_token' => 'challenge-token', 'code' => 'ABCD2345', 'event_id' => 'evt3'],
		]);
		$this->assertTrue($r['verified']);
		$this->assertSame('lookup-token', $r['lookup_token']);
		$this->assertTrue($r['presale_access']);
		$this->assertSame($access->getExpiresAt(), $r['presale_expires_at']);
	}

	public function testFamilyVerifyRejectsBadCode(): void {
		$fam = $this->families();
		$fam->method('verifyLookupChallenge')->willReturn(null);
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->expects($this->never())->method('findByRemoteId');
		$svc = $this->service(['families' => $fam, 'eventMapper' => $em]);
		$this->expectException(ApiException::class);
		$svc->handleV2([
			'action' => 'family_verify',
			'verify' => ['challenge_token' => 'challenge-token', 'code' => 'bad'],
		]);
	}

	public function testNewRegistrationDuringPresaleWithoutAccessBecomesPending(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);

		$event = $this->event(true);
		$event->setFee('10.00');
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($event);
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$am = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$am->method('findActive')->willReturn(null);
		$fam = $this->families();
		$fam->method('resolveFamily')->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->expects($this->never())->method('provider');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'accessMapper' => $am, 'families' => $fam, 'modules' => $modules]);

		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3', 'status' => 'active', 'name' => 'Emma M.'],
		]);
		$this->assertSame('pending', $r['status']);
		$this->assertFalse($r['presale_access']);
	}

	public function testNewRegistrationDuringPresaleWithAccessBecomesActive(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);
		$access = new PresaleAccess();
		$access->setEventId(3);
		$access->setChildId(7);
		$access->setExpiresAt(time() + 3600);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event(true));
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$am = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$am->method('findActive')->willReturn($access);
		$fam = $this->families();
		$fam->method('resolveFamily')->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'accessMapper' => $am, 'families' => $fam]);

		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3', 'status' => 'active', 'name' => 'Emma M.'],
		]);
		$this->assertSame('active', $r['status']);
		$this->assertTrue($r['presale_access']);
	}

	public function testRemoteActiveStatusCannotApprovePendingDuringPresale(): void {
		$existing = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
		$existing->setId(88);
		$existing->setChildId(7);
		$existing->setStatus('pending');

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event(true));
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn($existing);
		$rm->method('update')->willReturnCallback(fn ($r) => $r);
		$am = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$am->method('findActive')->willReturn(null);
		$fam = $this->families();
		$fam->expects($this->never())->method('resolveFamily');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'accessMapper' => $am, 'families' => $fam]);

		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3', 'status' => 'active'],
		]);
		$this->assertSame('pending', $r['status']);
	}


	public function testRegistrationStatusActionReturnsCurrentState(): void {
		$existing = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
		$existing->setId(88);
		$existing->setStatus('pending');
		$existing->setPaymentState('open');
		$existing->setChildId(7);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event(true));
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->with(3, 'wp-1')->willReturn($existing);
		$rm->expects($this->never())->method('update');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm]);
		$r = $svc->handleV2([
			'action' => 'registration_status',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3'],
		]);
		$this->assertSame(88, $r['registration_id']);
		$this->assertSame('pending', $r['status']);
		$this->assertSame('open', $r['payment_state']);
		$this->assertArrayHasKey('payment_ref', $r);
		$this->assertFalse($r['presale_access']);
	}

	public function testRemotePendingStatusIsRejected(): void {
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event(true));
		$svc = $this->service(['eventMapper' => $em]);
		$this->expectException(ApiException::class);
		$svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3', 'status' => 'pending'],
		]);
	}

	public function testRegistrationRejectsOverlongRemoteId(): void {
		$this->expectException(ApiException::class);
		$this->service()->handleV2([
			'action' => 'registration',
			'registration' => ['id' => str_repeat('x', 101), 'event_id' => 'evt3', 'name' => 'Emma M.'],
		]);
	}

	public function testNewRegistrationRequiresName(): void {
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$fam = $this->families();
		$fam->expects($this->never())->method('resolveFamily');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam]);

		$this->expectException(ApiException::class);
		$svc->handleV2([
			'action' => 'registration',
			'registration' => ['id' => 'wp-1', 'event_id' => 'evt3'],
		]);
	}

	public function testRegistrationRejectsOversizedData(): void {
		$existing = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
		$existing->setId(88);
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn($existing);
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm]);

		$this->expectException(ApiException::class);
		$svc->handleV2([
			'action' => 'registration',
			'registration' => [
				'id' => 'wp-1', 'event_id' => 'evt3',
				'data' => ['answer' => str_repeat('x', 16384)],
			],
		]);
	}

	public function testUnknownAction(): void {
		$this->expectException(ApiException::class);
		$this->service()->handleV2(['action' => 'bogus']);
	}

	public function testRegistrationWithMembershipGroupCreatesClaim(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$fam = $this->families();
		$fam->method('resolveFamily')
			->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$memberships = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::class);
		$memberships->expects($this->once())->method('claim')->with(7, 'Stamm A', 'sync')->willReturn('pending');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam, 'modules' => $modules, 'memberships' => $memberships]);
		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => [
				'id' => 'wp-1', 'event_id' => 'evt3', 'name' => 'Emma M.', 'membership_group' => 'Stamm A',
				'child' => ['first_name' => 'Emma', 'last_name' => 'M', 'birthdate' => '2014-03-02'],
				'guardian' => ['name' => 'Max M'],
			],
		]);
		$this->assertSame('pending', $r['membership_claim']);
	}

	public function testRegistrationWithoutMembershipGroupSkipsClaim(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$fam = $this->families();
		$fam->method('resolveFamily')
			->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$memberships = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::class);
		$memberships->expects($this->never())->method('claim');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam, 'modules' => $modules, 'memberships' => $memberships]);
		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => [
				'id' => 'wp-1', 'event_id' => 'evt3', 'name' => 'Emma M.',
				'child' => ['first_name' => 'Emma', 'last_name' => 'M', 'birthdate' => '2014-03-02'],
				'guardian' => ['name' => 'Max M'],
			],
		]);
		$this->assertNull($r['membership_claim']);
	}

	public function testRegistrationIgnoresOversizedMembershipGroup(): void {
		$child = new Child();
		$child->setId(7);
		$guardian = new Guardian();
		$guardian->setId(2);

		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findByRemote')->willReturn(null);
		$rm->method('insert')->willReturnCallback(function ($r) { $r->setId(88); return $r; });
		$fam = $this->families();
		$fam->method('resolveFamily')
			->willReturn(['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null]);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$memberships = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::class);
		$memberships->expects($this->never())->method('claim');
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm, 'families' => $fam, 'modules' => $modules, 'memberships' => $memberships]);
		$r = $svc->handleV2([
			'action' => 'registration',
			'registration' => [
				'id' => 'wp-1', 'event_id' => 'evt3', 'name' => 'Emma M.', 'membership_group' => str_repeat('x', 2000),
				'child' => ['first_name' => 'Emma', 'last_name' => 'M', 'birthdate' => '2014-03-02'],
				'guardian' => ['name' => 'Max M'],
			],
		]);
		$this->assertSame(88, $r['registration_id']);
		$this->assertNull($r['membership_claim']);
	}

	public function testRegistrationChangesArePagedAndCarryNoPersonalData(): void {
		$r = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
		$r->setId(8);
		$r->setEventId(3);
		$r->setRemoteRegId('wp-8');
		$r->setName('Emma Mustermann');
		$r->setEmail('max@example.org');
		$r->setStatus('waitlisted');
		$r->setUpdatedAt(500);
		$em = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('find')->willReturn($this->event());
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$row = ['registration' => $r, 'event_remote_id' => 'evt3'];
		$rm->method('findChangedSince')->willReturnCallback(fn (int $since, int $after, int $limit) => $since === 0 ? array_fill(0, $limit, $row) : [$row]);
		$svc = $this->service(['eventMapper' => $em, 'regMapper' => $rm]);
		$call = fn (mixed $since, mixed $after = 0) => $svc->handleV2(['action' => 'registration_changes', 'changes' => ['since' => $since, 'after_id' => $after]]);

		$first = $call(0);
		$this->assertSame([true, 500, 8], [$first['more'], $first['since'], $first['after_id']]);
		$second = $call(500, 8);
		$this->assertSame([false, 0], [$second['more'], $second['after_id']]);
		$this->assertGreaterThan(time() - 60, $second['since']);
		$this->assertSame(['id' => 'wp-8', 'event_id' => 'evt3', 'changed_at' => 500, 'status' => 'pending', 'waitlisted' => true, 'ticket' => 'regular', 'price' => 0.0,
			'awaiting_membership' => false, 'cancel_reason' => null, 'declined' => false, 'membership_rejection' => null, 'payment_state' => 'open', 'payment_ref' => null], $second['registrations'][0]);
		$this->expectException(ApiException::class);
		$call('0');
	}

	public function testEventFlyerActionReturnsApprovedFlyer(): void {
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->with('evt3')->willReturn($this->event());
		$known = str_repeat('a', 64);
		$flyer = ['sha256' => str_repeat('b', 64), 'size' => 8, 'data' => 'JVBERi0='];
		$flyers = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\Sync\FlyerSyncService::class);
		$flyers->expects($this->once())->method('approvedFlyer')->with(3, $known)->willReturn($flyer);
		$svc = $this->service(['eventMapper' => $em, 'flyers' => $flyers]);

		$this->assertSame(['flyer' => $flyer, 'features' => ['emergency_contacts', 'registration_changes', 'family_profile', 'sibling_price', 'consents'],
			'places' => ['free' => null, 'waitlist' => false]], $svc->handleV2([
			'action' => 'event_flyer',
			'flyer' => ['event_id' => 'evt3', 'known_sha256' => $known],
		]));
	}

	public function testEventFlyerActionRejectsUnknownEvent(): void {
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->method('findByRemoteId')->willReturn(null);
		$flyers = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\Sync\FlyerSyncService::class);
		$flyers->expects($this->never())->method('approvedFlyer');
		$svc = $this->service(['eventMapper' => $em, 'flyers' => $flyers]);
		try {
			$svc->handleV2(['action' => 'event_flyer', 'flyer' => ['event_id' => 'nope']]);
			$this->fail('expected ApiException');
		} catch (ApiException $e) {
			$this->assertSame(404, $e->getStatus());
		}
	}

	public function testEventFlyerActionRejectsEmptyEventId(): void {
		$em = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$em->expects($this->never())->method('findByRemoteId');
		$svc = $this->service(['eventMapper' => $em]);
		try {
			$svc->handleV2(['action' => 'event_flyer', 'flyer' => ['event_id' => ' ']]);
			$this->fail('expected ApiException');
		} catch (ApiException $e) {
			$this->assertSame(404, $e->getStatus());
		}
	}
}
