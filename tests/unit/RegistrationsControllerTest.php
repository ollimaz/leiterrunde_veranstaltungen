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
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService::class),
		);
		$sync->expects($this->once())->method('announceRegistrations');

		$response = $controller->update(88, 'active');
		$this->assertSame(200, $response->getStatus());
		$this->assertContains('presale.verify', $required);
	}

	#[DataProvider('cancelProvider')]
	public function testCancellingDropsOnlyAnUnpaidClaim(string $from, string $payment, int $drops): void {
		$registration = new Registration();
		$registration->setId(88);
		$registration->setEventId(3);
		$registration->setStatus($from);
		$registration->setPaymentState($payment);
		$registration->setObligationId(12);
		$ns = 'OCA\\LeiterrundeVeranstaltungen\\';
		$mapper = $this->createStub($ns . 'Db\\RegistrationMapper');
		$mapper->method('find')->willReturn($registration);
		$mapper->method('update')->willReturnArgument(0);
		$claims = $this->createMock(\OCA\Leiterrunde\Module\IObligationProvider::class);
		$claims->expects($this->exactly($drops))->method('cancelIfUnpaid')->with(12);
		$modules = $this->createStub(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn($claims);
		$audit = $this->createStub(\OCA\Leiterrunde\Service\AuditService::class);
		$log = $this->createStub(\Psr\Log\LoggerInterface::class);
		$events = $this->createStub($ns . 'Db\\EventMapper');
		$approval = new \OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService($mapper, $events,
			$this->createStub($ns . 'Db\\PresaleAccessMapper'), $this->createStub($ns . 'Db\\MembershipVerificationMapper'), $modules, $audit, $log, $this->createStub($ns . 'Service\\EventAccountService'));
		$controller = new RegistrationsController($this->createStub(\OCP\IRequest::class), $log,
			$this->createStub(\OCA\Leiterrunde\Service\PermissionService::class), $mapper, $events, $approval, $audit, $modules,
			$this->createStub($ns . 'Service\\RegistrationDetailsService'), $this->createStub($ns . 'Service\\Sync\\EventSyncService'),
			$this->createStub($ns . 'Service\\KioskService'), $this->createStub($ns . 'Service\\ManualRegistrationService'),
			$this->createStub($ns . 'Service\\RegistrationAccessService'));
		$this->assertSame(200, $controller->update(88, 'cancelled')->getStatus());
		$this->assertSame(['cancelled', $payment, 12], [$registration->getStatus(), $registration->getPaymentState(), $registration->getObligationId()]);
	}

	public function testPresaleNeedsAnExplicitYesForEveryoneElse(): void {
		$ns = 'OCA\\LeiterrundeVeranstaltungen\\';
		$registration = new Registration();
		$registration->setId(88);
		$registration->setEventId(3);
		$registration->setChildId(7);
		$registration->setStatus('pending');
		$event = new Event();
		$event->setId(3);
		$event->setPresaleEnabled(true);
		$event->setPresaleUntil(date('Y-m-d', time() + 86400));
		$member = null;
		$mapper = $this->createStub($ns . 'Db\\RegistrationMapper');
		$mapper->method('find')->willReturn($registration);
		$mapper->method('update')->willReturnArgument(0);
		$events = $this->createStub($ns . 'Db\\EventMapper');
		$events->method('find')->willReturn($event);
		$members = $this->createStub($ns . 'Db\\MembershipVerificationMapper');
		$members->method('findForChild')->willReturnCallback(static function () use (&$member) { return $member; });
		$modules = $this->createStub(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$audited = [];
		$audit = $this->createStub(\OCA\Leiterrunde\Service\AuditService::class);
		$audit->method('diff')->willReturnCallback(static function ($type, $id, $before, $after) use (&$audited): void { $audited = $after; });
		$log = $this->createStub(\Psr\Log\LoggerInterface::class);
		$approval = new \OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService($mapper, $events,
			$this->createStub($ns . 'Db\\PresaleAccessMapper'), $members, $modules, $audit, $log, $this->createStub($ns . 'Service\\EventAccountService'));
		$controller = new RegistrationsController($this->createStub(\OCP\IRequest::class), $log,
			$this->createStub(\OCA\Leiterrunde\Service\PermissionService::class), $mapper, $events, $approval, $audit, $modules,
			$this->createStub($ns . 'Service\\RegistrationDetailsService'), $this->createStub($ns . 'Service\\Sync\\EventSyncService'),
			$this->createStub($ns . 'Service\\KioskService'), $this->createStub($ns . 'Service\\ManualRegistrationService'),
			$this->createStub($ns . 'Service\\RegistrationAccessService'));

		try {
			$controller->update(88, 'active'); // rendering the error needs the Nextcloud container
		} catch (\Throwable) {
		}
		$this->assertSame('pending', $registration->getStatus());
		$this->assertSame(200, $controller->update(88, 'active', null, null, null, true)->getStatus());
		$this->assertSame('active', $registration->getStatus());

		$controller->update(88, 'cancelled', null, null, ' Doppelt angemeldet ');
		$this->assertSame(['cancelled', 'Doppelt angemeldet'], [$registration->getStatus(), $registration->getCancelReason()]);
		$this->assertArrayNotHasKey('cancel_reason', $audited, 'free text stays out of the change log');
		$member = new \OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification();
		$member->setStatus('verified');
		$controller->update(88, 'active');
		$this->assertSame(['active', null], [$registration->getStatus(), $registration->getCancelReason()], 'a verified member needs no extra yes');

		foreach (['pending', 'waitlisted'] as $open) {
			$registration->setStatus($open);
			$controller->update(88, 'cancelled', null, null, 'Leider voll', false, true);
			$this->assertSame(['cancelled', 1, 'Leider voll'], [$registration->getStatus(), $registration->getDeclined(), $registration->getCancelReason()]);
			$controller->update(88, 'active');
			$this->assertSame(['active', 0], [$registration->getStatus(), $registration->getDeclined()]);
		}
		try {
			$controller->update(88, 'cancelled', null, null, 'Zu spät', false, true);
		} catch (\Throwable) {
		}
		$this->assertSame('active', $registration->getStatus(), 'someone confirmed it in the meantime');
		$controller->update(88, 'cancelled');
		$this->assertSame(['cancelled', 0], [$registration->getStatus(), $registration->getDeclined()]);
	}

	public static function cancelProvider(): array {
		return [
			'unpaid' => ['active', 'open', 1],
			'waived' => ['active', 'waived', 1],
			'paid' => ['active', 'paid', 0],
			'cancelled before' => ['cancelled', 'open', 0],
		];
	}

	public static function inactiveStatusProvider(): array {
		return [
			'pending' => ['pending'],
			'cancelled' => ['cancelled'],
			'waitlisted' => ['waitlisted'],
		];
	}
}
