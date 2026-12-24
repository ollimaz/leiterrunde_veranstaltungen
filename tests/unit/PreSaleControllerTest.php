<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Controller\Api\PresaleController;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use PHPUnit\Framework\TestCase;

class PreSaleControllerTest extends TestCase {
	public function testCandidatesReturnsChildrenAndActiveRegistrationFlag(): void {
		$event = new Event();
		$event->setId(3);

		$active = new Registration();
		$active->setChildId(7);
		$active->setStatus('active');
		$pending = new Registration();
		$pending->setChildId(8);
		$pending->setStatus('pending');

		$childA = new Child();
		$childA->setId(7);
		$childA->setFirstName('Emma');
		$childA->setLastName('Mustermann');
		$childA->setBirthdate('2014-03-02');
		$childA->setLinkState(Child::LINK_CONFIRMED);
		$childB = new Child();
		$childB->setId(8);
		$childB->setFirstName('Lena');
		$childB->setLastName('Beispiel');
		$childB->setBirthdate('2015-04-03');
		$childB->setLinkState(Child::LINK_CONFIRMED);

		$eventMapper = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$eventMapper->method('find')->with(3)->willReturn($event);
		$registrationMapper = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$registrationMapper->method('findForEvent')->with(3)->willReturn([$active, $pending]);
		$childMapper = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$childMapper->method('findPresaleCandidates')->willReturn([$childA, $childB]);

		$controller = new PresaleController(
			$this->createStub(\OCP\IRequest::class),
			$this->createStub(\Psr\Log\LoggerInterface::class),
			$this->createStub(\OCA\Leiterrunde\Service\PermissionService::class),
			$eventMapper,
			$childMapper,
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			$registrationMapper,
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\PresaleAccessService::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
		);

		$response = $controller->candidates(3);
		$data = $response->getData();
		$this->assertCount(2, $data);
		$this->assertSame('Emma Mustermann', $data[0]['name']);
		$this->assertTrue($data[0]['has_active_registration']);
		$this->assertSame('Lena Beispiel', $data[1]['name']);
		$this->assertFalse($data[1]['has_active_registration']);
	}
}
