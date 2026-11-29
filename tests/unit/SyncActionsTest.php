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
use OCA\LeiterrundeVeranstaltungen\Service\Sync\RegistrationSyncService;
use PHPUnit\Framework\TestCase;

class SyncActionsTest extends TestCase {
	private function service(array $deps = []): RegistrationSyncService {
		$deps += [
			'eventMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			'regMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class),
			'modules' => $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class),
			'families' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class),
		];
		return new RegistrationSyncService(
			$deps['eventMapper'], $deps['regMapper'], $deps['modules'], $deps['families'],
		);
	}

	private function event(): Event {
		$e = new Event();
		$e->setId(3);
		$e->setTitle('Zeltlager');
		$e->setStartDate('2027-07-01');
		return $e;
	}

	public function testFamilyLookupAction(): void {
		$fam = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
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
		$fam = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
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
		$fam = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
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
		$fam = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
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
		$fam = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyService::class);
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

	public function testUnknownAction(): void {
		$this->expectException(ApiException::class);
		$this->service()->handleV2(['action' => 'bogus']);
	}
}
