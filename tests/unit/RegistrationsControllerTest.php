<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Controller\Api\RegistrationsController;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegistrationsControllerTest extends TestCase {
	#[DataProvider('inactiveStatusProvider')]
	public function testActivationFromInactiveStatusRequiresPreSaleVerificationCapability(string $initialStatus): void {
		$registration = new Registration();
		$registration->setId(88);
		$registration->setEventId(3);
		$registration->setStatus($initialStatus);
		$event = new Event();
		$event->setId(3);

		$required = [];
		$perm = $this->createStub(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('require')->willReturnCallback(static function (string $cap) use (&$required): void {
			$required[] = $cap;
		});
		$mapper = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$mapper->method('find')->with(88)->willReturn($registration);
		$mapper->method('update')->willReturnCallback(static fn ($r) => $r);
		$eventMapper = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->with(3)->willReturn($event);
		$approval = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class);
		$approval->method('activate')->willReturnCallback(static fn ($r) => $r);

		$sync = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class);
		$controller = new RegistrationsController(
			$this->createStub(\OCP\IRequest::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
			$perm,
			$mapper,
			$eventMapper,
			$approval,
			$this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
			$this->createStub(\OCA\Leiterrunde\Module\ModuleRegistry::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService::class),
			$sync,
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\KioskService::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ManualRegistrationService::class),
		);
		$sync->expects($this->once())->method('announceRegistrations');

		$response = $controller->update(88, 'active');
		$this->assertSame(200, $response->getStatus());
		$this->assertContains('presale.verify', $required);
	}

	public static function inactiveStatusProvider(): array {
		return [
			'pending' => ['pending'],
			'cancelled' => ['cancelled'],
			'waitlisted' => ['waitlisted'],
		];
	}
}
