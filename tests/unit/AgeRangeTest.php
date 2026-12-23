<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\AgeRange;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AgeRangeTest extends TestCase {
	public static function ages(): array {
		return [
			'day before the birthday' => ['2021-07-25', 5, AgeRange::YOUNG],
			'birthday on the first day' => ['2021-07-24', 6, null],
			'last day at the maximum age' => ['2014-07-25', 12, null],
			'turns 13 on the first day' => ['2014-07-24', 13, AgeRange::OLD],
			'born on February 29' => ['2016-02-29', 11, null],
			'born after the event' => ['2028-01-01', null, null],
			'invalid date' => ['2014-02-31', null, null],
			'no birthdate' => [null, null, null],
		];
	}

	#[DataProvider('ages')]
	public function testAgeOnTheFirstDayDecides(?string $birthdate, ?int $age, ?string $warning): void {
		$event = self::event(6, 12);
		$this->assertSame($age, AgeRange::ageOn($birthdate, $event->getStartDate()));
		$this->assertSame($warning, AgeRange::check($event, $age));
	}

	public function testOpenEnds(): void {
		$this->assertNull(AgeRange::check(self::event(null, null), 3));
		$this->assertNull(AgeRange::check(self::event(6, null), 80));
		$this->assertNull(AgeRange::check(self::event(null, 12), 0));
		$this->assertSame(AgeRange::YOUNG, AgeRange::check(self::event(1, null), 0));
	}

	public function testRejectsImpossibleRanges(): void {
		AgeRange::validate(8, 8);
		foreach ([[-1, null], [null, 121], [9, 8]] as [$min, $max]) {
			try {
				AgeRange::validate($min, $max);
				$this->fail('accepted');
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
		}
	}

	public function testEveryReaderSeesTheAgeWarningButNoFamilyData(): void {
		$row = $this->row([]);
		$this->assertSame(5, $row['age']);
		$this->assertSame(AgeRange::YOUNG, $row['age_warning']);
		foreach (['birthdate', 'guardian', 'membership'] as $key) {
			$this->assertArrayNotHasKey($key, $row);
		}
	}

	public function testFamilyDataNeedsItsPermission(): void {
		$row = $this->row(['families.read']);
		$this->assertSame('2021-12-01', $row['birthdate']);
		$this->assertSame('Kim Muster', $row['guardian']['name']);
		$this->assertSame('12345 Musterstadt', $row['guardian']['city']);
		$this->assertSame([['name' => 'Oma', 'phone' => '0123']], $row['guardian']['emergency_contacts']);
		$this->assertArrayNotHasKey('membership', $row);
	}

	public function testMembershipNeedsItsPermission(): void {
		$row = $this->row(['presale.verify']);
		$this->assertSame('1024', $row['membership']['member_number']);
		$this->assertArrayNotHasKey('guardian', $row);
	}

	public function testRegistrationWithoutFamily(): void {
		$row = $this->row(['families.read', 'presale.verify'], false);
		$this->assertNull($row['age']);
		$this->assertNull($row['age_warning']);
		$this->assertNull($row['guardian']);
		$this->assertNull($row['membership']);
	}

	private static function event(?int $min, ?int $max): Event {
		$e = new Event();
		$e->setId(3);
		$e->setStartDate('2027-07-24');
		$e->setAgeMin($min);
		$e->setAgeMax($max);
		return $e;
	}

	private function row(array $caps, bool $family = true): array {
		$child = new Child();
		$child->setId(7);
		$child->setBirthdate('2021-12-01');
		$guardian = new Guardian();
		$guardian->setId(9);
		$guardian->setName('Kim Muster');
		$guardian->setZip('12345');
		$guardian->setCity('Musterstadt');
		$guardian->applyEmergencyContacts([['name' => 'Oma', 'phone' => '0123']]);
		$membership = new MembershipVerification();
		$membership->setChildId(7);
		$membership->setMemberNumber('1024');
		$r = new Registration();
		$r->setId(1);
		$r->setEventId(3);
		$r->setChildId($family ? 7 : null);
		$r->setGuardianId($family ? 9 : null);

		$perm = $this->createStub(PermissionService::class);
		$perm->method('has')->willReturnCallback(static fn (string $cap) => in_array($cap, $caps, true));
		$children = $this->createStub(ChildMapper::class);
		$children->method('findByIds')->willReturnCallback(static fn (array $ids) => $ids === [7] ? [$child] : []);
		$guardians = $this->createStub(GuardianMapper::class);
		$guardians->method('findByIds')->willReturnCallback(static fn (array $ids) => $ids === [9] ? [$guardian] : []);
		$memberships = $this->createStub(MembershipVerificationMapper::class);
		$memberships->method('findForChildren')->willReturnCallback(static fn (array $ids) => $ids === [7] ? [$membership] : []);
		return (new RegistrationDetailsService($perm, $children, $guardians, $memberships))->rows([$r], [self::event(6, 12)])[0];
	}
}
