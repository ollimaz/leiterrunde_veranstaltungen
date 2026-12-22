<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use PHPUnit\Framework\TestCase;

class RegistrationApprovalServiceTest extends TestCase {
	public function testApproveDueActivatesAndCreatesObligation(): void {
		$now = strtotime('2027-01-02 12:00:00');
		$event = new Event();
		$event->setId(3);
		$event->setTitle('Zeltlager');
		$event->setStartDate('2027-07-01');
		$event->setFee('25.00');
		$event->setPresaleEnabled(true);
		$event->setPresaleUntil('2027-01-01');

		$registration = new Registration();
		$registration->setId(88);
		$registration->setEventId(3);
		$registration->setRemoteRegId('wp-9');
		$registration->setName('Emma Mustermann');
		$registration->setStatus('pending');

		$regMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$regMapper->method('findPendingDue')->with('2027-01-02')->willReturn([$registration]);
		$regMapper->method('update')->willReturnCallback(static fn ($r) => $r);
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->with(3)->willReturn($event);
		$accessMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$provider = $this->createMock(IObligationProvider::class);
		$provider->expects($this->once())->method('ensure')
			->with('EVT3-REGwp-9', 'Emma Mustermann', 'Teilnahmebeitrag: Zeltlager', '25.00', '2027-07-01', 88, null)
			->willReturn(99);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->with(IObligationProvider::class)->willReturn($provider);
		$audit = $this->createMock(\OCA\Leiterrunde\Service\AuditService::class);
		$audit->expects($this->once())->method('diff')->with('registration', 88);

		$service = new RegistrationApprovalService($regMapper, $eventMapper, $accessMapper, $modules, $audit, $this->createStub(\Psr\Log\LoggerInterface::class));
		$this->assertSame([88], $service->approveDue($now));
		$this->assertSame('active', $registration->getStatus());
		$this->assertSame('EVT3-REGwp-9', $registration->getPaymentRef());
		$this->assertSame(99, $registration->getObligationId());
	}

	public function testPresaleWindowIsInclusiveOfEndDate(): void {
		$event = new Event();
		$event->setPresaleEnabled(true);
		$event->setPresaleUntil('2027-01-01');
		$service = new RegistrationApprovalService(
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			$this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class),
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
		);
		$this->assertTrue($service->isPresaleActive($event, strtotime('2027-01-01 23:59:59')));
		$this->assertFalse($service->isPresaleActive($event, strtotime('2027-01-02 00:00:00')));
	}
	public function testActivatePendingForChildOnlyApprovesMatchingPendingRegistration(): void {
		$event = new Event();
		$event->setId(3);
		$event->setTitle('Zeltlager');
		$event->setStartDate('2027-07-01');

		$match = new Registration();
		$match->setId(88);
		$match->setEventId(3);
		$match->setChildId(7);
		$match->setStatus('pending');
		$otherChild = new Registration();
		$otherChild->setId(89);
		$otherChild->setEventId(3);
		$otherChild->setChildId(8);
		$otherChild->setStatus('pending');
		$alreadyActive = new Registration();
		$alreadyActive->setId(90);
		$alreadyActive->setEventId(3);
		$alreadyActive->setChildId(7);
		$alreadyActive->setStatus('active');

		$regMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$regMapper->method('findForEvent')->with(3)->willReturn([$match, $otherChild, $alreadyActive]);
		$regMapper->method('update')->willReturnCallback(static fn ($r) => $r);
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn(null);
		$service = new RegistrationApprovalService(
			$regMapper,
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			$modules,
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
		);

		$this->assertSame([88], $service->activatePendingForChild($event, 7));
		$this->assertSame('active', $match->getStatus());
		$this->assertSame('pending', $otherChild->getStatus());
		$this->assertSame('active', $alreadyActive->getStatus());
	}

	public function testApproveDueContinuesAfterObligationFailure(): void {
		$now = strtotime('2027-01-02 12:00:00');
		$feeEvent = new Event();
		$feeEvent->setId(3);
		$feeEvent->setTitle('Zeltlager');
		$feeEvent->setStartDate('2027-07-01');
		$feeEvent->setFee('25.00');
		$freeEvent = new Event();
		$freeEvent->setId(4);
		$freeEvent->setTitle('Gruppenstunde');
		$freeEvent->setStartDate('2027-07-02');

		$failed = new Registration();
		$failed->setId(88);
		$failed->setEventId(3);
		$failed->setRemoteRegId('wp-8');
		$failed->setName('Emma Mustermann');
		$failed->setStatus('pending');
		$approved = new Registration();
		$approved->setId(89);
		$approved->setEventId(4);
		$approved->setStatus('pending');

		$regMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$regMapper->method('findPendingDue')->willReturn([$failed, $approved]);
		$regMapper->method('update')->willReturnCallback(static fn ($r) => $r);
		$eventMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->willReturnCallback(static fn (int $id) => $id === 3 ? $feeEvent : $freeEvent);
		$provider = $this->createMock(IObligationProvider::class);
		$provider->method('ensure')->willThrowException(new \RuntimeException('finance unavailable'));
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn($provider);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$service = new RegistrationApprovalService(
			$regMapper,
			$eventMapper,
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			$modules,
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			$logger,
		);

		$this->assertSame([89], $service->approveDue($now));
		$this->assertSame('pending', $failed->getStatus());
		$this->assertSame('active', $approved->getStatus());
	}

	public function testObligationFailureLeavesPendingRegistrationUnapproved(): void {
		$event = new Event();
		$event->setId(3);
		$event->setTitle('Zeltlager');
		$event->setStartDate('2027-07-01');
		$event->setFee('25.00');
		$registration = new Registration();
		$registration->setId(88);
		$registration->setEventId(3);
		$registration->setRemoteRegId('wp-9');
		$registration->setStatus('pending');

		$regMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$regMapper->method('update')->willReturnCallback(static fn ($r) => $r);
		$provider = $this->createMock(IObligationProvider::class);
		$provider->method('ensure')->willThrowException(new \RuntimeException('finance unavailable'));
		$modules = $this->createMock(\OCA\Leiterrunde\Module\ModuleRegistry::class);
		$modules->method('provider')->willReturn($provider);
		$service = new RegistrationApprovalService(
			$regMapper,
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			$modules,
			$this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
		);

		try {
			$service->activate($registration, $event);
			$this->fail('expected obligation failure');
		} catch (\RuntimeException) {
		}
		$this->assertSame('pending', $registration->getStatus());
	}

}
