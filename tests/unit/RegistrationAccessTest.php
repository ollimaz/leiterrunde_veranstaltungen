<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Controller\Api\RegistrationsController;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegistrationAccessTest extends TestCase {
	/** The user is in the team of event 3, if the person is linked to the account. */
	private function access(array $caps, bool $linked = true): RegistrationAccessService {
		$user = $this->createStub(\OCP\IUser::class);
		$user->method('getUID')->willReturn('kim');
		$person = new Person();
		$person->setId(5);
		$perm = $this->createStub(PermissionService::class);
		$perm->method('has')->willReturnCallback(static fn (string $cap) => in_array($cap, $caps, true));
		$perm->method('requireLoggedIn')->willReturn($user);
		$perm->method('currentPerson')->willReturn($person); // found by its email address
		$persons = $this->createStub(PersonMapper::class);
		$persons->method('findByUserId')->willReturn($linked ? $person : null);
		$team = $this->createStub(EventTeamMapper::class);
		$team->method('eventIdsForPerson')->willReturnCallback(static fn (int $id) => $id === 5 ? [3] : []);
		return new RegistrationAccessService($perm, $team, $persons);
	}

	public static function cases(): array {
		return [
			'own team' => [['registrations.read'], true, true, false],
			'team without the permission' => [[], true, false, false],
			'same email address only' => [['registrations.read'], false, false, false],
			'all details' => [['registrations.read', 'registrations.details'], false, true, true],
			'families do not count' => [['registrations.read', 'families.read', 'presale.verify', 'events.write'], false, false, false],
		];
	}

	#[DataProvider('cases')]
	public function testWhoSeesDetails(array $caps, bool $linked, bool $ownEvent, bool $otherEvent): void {
		$access = $this->access($caps, $linked);
		$this->assertSame([$ownEvent, $otherEvent], [$access->seesDetails(3), $access->seesDetails(4)]);
	}

	private static function registration(int $id, int $eventId, string $status = 'active'): Registration {
		$r = new Registration();
		$r->setId($id);
		$r->setEventId($eventId);
		$r->setStatus($status);
		$r->setName('Mia Muster');
		$r->setEmail('kim@example.org');
		$r->setData('{"allergien":"Nüsse"}');
		return $r;
	}

	public function testOtherEventsShowOnlyNames(): void {
		$service = new RegistrationDetailsService($this->access(['registrations.read']), $this->createStub(ChildMapper::class),
			$this->createStub(GuardianMapper::class), $this->createStub(MembershipVerificationMapper::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper::class));
		$rows = array_column($service->rows([self::registration(1, 3), self::registration(2, 4), self::registration(3, 4, 'cancelled')], []), null, 'id');
		$this->assertSame('kim@example.org', $rows[1]['email']);
		$this->assertSame(['id' => 2, 'event_id' => 4, 'name' => 'Mia Muster', 'status' => 'active', 'limited' => true], $rows[2]);
		$this->assertArrayNotHasKey(3, $rows);
	}

	public function testOnlyTheTeamChangesARegistration(): void {
		$ns = 'OCA\\LeiterrundeVeranstaltungen\\';
		$mapper = $this->createMock(RegistrationMapper::class);
		$mapper->method('find')->willReturn(self::registration(2, 4));
		$mapper->expects($this->never())->method('update');
		$mapper->expects($this->never())->method('delete');
		$controller = new RegistrationsController($this->createStub(\OCP\IRequest::class), $this->createStub(\Psr\Log\LoggerInterface::class),
			$this->createStub(PermissionService::class), $mapper, $this->createStub($ns . 'Db\\EventMapper'),
			$this->createStub($ns . 'Service\\RegistrationApprovalService'), $this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
			$this->createStub(\OCA\Leiterrunde\Module\ModuleRegistry::class), $this->createStub($ns . 'Service\\RegistrationDetailsService'),
			$this->createStub($ns . 'Service\\Sync\\EventSyncService'), $this->createStub($ns . 'Service\\KioskService'),
			$this->createStub($ns . 'Service\\ManualRegistrationService'), $this->access(['registrations.read', 'events.write']));
		foreach ([fn () => $controller->update(2, null, 'paid'), fn () => $controller->destroy(2)] as $call) {
			try {
				$call();
			} catch (\Throwable) {
				// rendering the error needs the NC container
			}
		}
		$this->expectException(ApiException::class);
		$this->access(['registrations.read'])->requireDetails(4);
	}
}
