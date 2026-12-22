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
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Service\PresaleAccessService;
use PHPUnit\Framework\TestCase;

class PresaleAccessServiceTest extends TestCase {
	private function service(array $deps = []): PresaleAccessService {
		$hasCustomGuardianMapper = array_key_exists('guardianMapper', $deps);
		$deps += [
			'accessMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			'eventMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			'childMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class),
			'guardianMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class),
			'audit' => $this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			'approval' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class),
		];
		if (!$hasCustomGuardianMapper) {
			$guardian = new \OCA\LeiterrundeVeranstaltungen\Db\Guardian();
			$guardian->setConsent(true);
			$deps['guardianMapper']->method('find')->willReturn($guardian);
		}
		return new PresaleAccessService($deps['accessMapper'], $deps['eventMapper'], $deps['childMapper'], $deps['guardianMapper'], $deps['audit'], $deps['approval']);
	}

	private function event(): Event {
		$event = new Event();
		$event->setId(3);
		$event->setVerificationValidDays(14);
		return $event;
	}

	private function child(string $state = Child::LINK_CONFIRMED): Child {
		$child = new Child();
		$child->setId(7);
		$child->setLinkState($state);
		return $child;
	}

	public function testGrantUsesEventValidityByDefault(): void {
		$now = 1800000000;
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->with(3)->willReturn($this->event());
		$childMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('find')->with(7)->willReturn($this->child());
		$accessMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$accessMapper->method('findPair')->with(3, 7)->willReturn(null);
		$accessMapper->method('insert')->willReturnCallback(static function ($row) { $row->setId(11); return $row; });
		$approval = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class);
		$approval->expects($this->once())->method('activatePendingForChild')->with($this->isInstanceOf(Event::class), 7);
		$row = $this->service(['accessMapper' => $accessMapper, 'eventMapper' => $eventMapper, 'childMapper' => $childMapper, 'approval' => $approval])
			->grant(3, 7, null, 'admin', $now);
		$this->assertSame(11, $row->getId());
		$this->assertSame(PresaleAccess::STATUS_ACTIVE, $row->getStatus());
		$this->assertSame($now + 14 * 86400, $row->getExpiresAt());
		$this->assertSame('admin', $row->getGrantedBy());
	}

	public function testGrantRejectsUnconfirmedChild(): void {
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->willReturn($this->event());
		$childMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('find')->willReturn($this->child(Child::LINK_PENDING));
		$this->expectException(ApiException::class);
		$this->service(['eventMapper' => $eventMapper, 'childMapper' => $childMapper])->grant(3, 7, null, 'admin');
	}


	public function testGrantRejectsChildWithoutStorageConsent(): void {
		$guardian = new \OCA\LeiterrundeVeranstaltungen\Db\Guardian();
		$guardian->setConsent(false);
		$guardianMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$guardianMapper->method('find')->willReturn($guardian);
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->willReturn($this->event());
		$childMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('find')->willReturn($this->child());
		$this->expectException(ApiException::class);
		$this->service(['eventMapper' => $eventMapper, 'childMapper' => $childMapper, 'guardianMapper' => $guardianMapper])->grant(3, 7, null, 'admin');
	}

	public function testGrantRejectsChildDueForPurge(): void {
		$child = $this->child();
		$child->setPurgeAfter(1799999999);
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->willReturn($this->event());
		$childMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('find')->willReturn($child);
		$this->expectException(ApiException::class);
		$this->service(['eventMapper' => $eventMapper, 'childMapper' => $childMapper])->grant(3, 7, null, 'admin', 1800000000);
	}

	public function testRegrantClearsRevocation(): void {
		$now = 1800000000;
		$old = new PresaleAccess();
		$old->setId(11);
		$old->setStatus(PresaleAccess::STATUS_REVOKED);
		$old->setRevokedBy('admin');
		$old->setRevokedAt($now - 100);
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->willReturn($this->event());
		$childMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('find')->willReturn($this->child());
		$accessMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$accessMapper->method('findPair')->willReturn($old);
		$accessMapper->method('update')->willReturnCallback(static fn ($row) => $row);
		$row = $this->service(['accessMapper' => $accessMapper, 'eventMapper' => $eventMapper, 'childMapper' => $childMapper])
			->grant(3, 7, $now + 1000, 'vorstand', $now);
		$this->assertSame(PresaleAccess::STATUS_ACTIVE, $row->getStatus());
		$this->assertNull($row->getRevokedBy());
		$this->assertNull($row->getRevokedAt());
	}

	public function testRevokeIsAuditedStateChange(): void {
		$now = 1800000000;
		$row = new PresaleAccess();
		$row->setId(11);
		$row->setStatus(PresaleAccess::STATUS_ACTIVE);
		$row->setExpiresAt($now + 1000);
		$accessMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$accessMapper->expects($this->once())->method('update')->willReturnCallback(static fn ($row) => $row);
		$audit = $this->createMock(\OCA\Leiterrunde\Service\AuditService::class);
		$audit->expects($this->once())->method('diff')->with('presale_access', 11);
		$row = $this->service(['accessMapper' => $accessMapper, 'audit' => $audit])->revoke($row, 'admin', $now);
		$this->assertSame(PresaleAccess::STATUS_REVOKED, $row->getStatus());
		$this->assertSame('admin', $row->getRevokedBy());
		$this->assertSame($now, $row->getRevokedAt());
	}
}
