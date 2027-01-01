<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ForbiddenException;
use OCA\LeiterrundeVeranstaltungen\Controller\Api\FlyersController;
use OCA\LeiterrundeVeranstaltungen\Controller\Api\MembershipsController;
use PHPUnit\Framework\TestCase;

/**
 * Verifies every endpoint checks its capability server-side before touching
 * any data: when permission is denied, no mapper/service mutation is invoked.
 * (The 403 rendering path itself needs the Nextcloud server container and is
 * covered by the shared ApiController.)
 */
class CapabilityEnforcementTest extends TestCase {
	private function denyingPerm(array &$required): \OCA\Leiterrunde\Service\PermissionService {
		$perm = $this->createStub(\OCA\Leiterrunde\Service\PermissionService::class);
		$perm->method('require')->willReturnCallback(static function (string $cap) use (&$required): void {
			$required[] = $cap;
			throw new ForbiddenException('No permission');
		});
		return $perm;
	}

	public function testMembershipEndpointsRequirePresaleVerify(): void {
		$service = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\MembershipService::class);
		$service->expects($this->never())->method('verify');
		$service->expects($this->never())->method('reject');
		$service->expects($this->never())->method('confirm');
		$service->expects($this->never())->method('revoke');
		$mapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class);
		$mapper->expects($this->never())->method('findAll');
		$mapper->expects($this->never())->method('find');

		foreach (['index', 'update', 'verify', 'reject', 'confirm', 'revoke'] as $method) {
			$required = [];
			$controller = new MembershipsController(
				$this->createStub(\OCP\IRequest::class),
				$this->createStub(\Psr\Log\LoggerInterface::class),
				$this->denyingPerm($required),
				$mapper,
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class),
				$service,
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\MemberListService::class),
			);
			try {
				$method === 'index' ? $controller->index() : $controller->{$method}(1);
			} catch (\Throwable) {
				// error-response rendering needs the NC container; enforcement is what matters here
			}
			$cap = $method === 'update' ? 'families.write' : 'presale.verify';
			$this->assertContains($cap, $required, $method . ' must check ' . $cap . ' before any data access');
		}
	}

	public function testFlyerUploadAndDeleteRequireEventsWrite(): void {
		$flyerMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper::class);
		$flyerMapper->expects($this->never())->method('insert');
		$flyerMapper->expects($this->never())->method('delete');

		foreach (['upload', 'destroy'] as $method) {
			$required = [];
			$controller = new FlyersController(
				$this->createStub(\OCP\IRequest::class),
				$this->createStub(\Psr\Log\LoggerInterface::class),
				$this->denyingPerm($required),
				$flyerMapper,
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
				$this->createStub(\OCA\Leiterrunde\Service\DocumentStorageService::class),
				$this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
			);
			try {
				$controller->{$method}(1);
			} catch (\Throwable) {
			}
			$this->assertContains('events.write', $required, $method . ' must check events.write before any data access');
		}
	}

	public function testFlyerReviewRequiresFlyerApprove(): void {
		$flyerMapper = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper::class);
		$flyerMapper->expects($this->never())->method('update');

		foreach (['approve', 'reject'] as $method) {
			$required = [];
			$controller = new FlyersController(
				$this->createStub(\OCP\IRequest::class),
				$this->createStub(\Psr\Log\LoggerInterface::class),
				$this->denyingPerm($required),
				$flyerMapper,
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
				$this->createStub(\OCA\Leiterrunde\Service\DocumentStorageService::class),
				$this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
			);
			try {
				$controller->{$method}(1);
			} catch (\Throwable) {
			}
			$this->assertContains('flyer.approve', $required, $method . ' must check flyer.approve before any data access');
		}
	}

	public function testFlyerIndexAndFileRequireEventsRead(): void {
		foreach (['index', 'file'] as $method) {
			$required = [];
			$controller = new FlyersController(
				$this->createStub(\OCP\IRequest::class),
				$this->createStub(\Psr\Log\LoggerInterface::class),
				$this->denyingPerm($required),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class),
				$this->createStub(\OCA\Leiterrunde\Service\DocumentStorageService::class),
				$this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
			);
			try {
				$controller->{$method}(1);
			} catch (\Throwable) {
			}
			$this->assertContains('events.read', $required, $method . ' must check events.read before any data access');
		}
	}

	public function testDayPlanRequiresEventsReadAndWrite(): void {
		foreach (['index' => 'events.read', 'create' => 'events.write', 'update' => 'events.write', 'destroy' => 'events.write', 'duties' => 'events.read', 'saveDuties' => 'events.write', 'fromTemplate' => 'events.write'] as $method => $cap) {
			$events = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
			$events->expects($this->never())->method('find');
			$required = [];
			$controller = new \OCA\LeiterrundeVeranstaltungen\Controller\Api\ScheduleController(
				$this->createStub(\OCP\IRequest::class),
				$this->createStub(\Psr\Log\LoggerInterface::class),
				$this->denyingPerm($required),
				$events,
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ScheduleService::class),
				$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService::class),
				$this->createStub(\OCA\Leiterrunde\Service\AuditService::class),
			);
			try {
				$controller->{$method}(1, ...match ($method) {
					'update', 'destroy' => [1],
					'saveDuties' => [[]],
					'fromTemplate' => ['zeltlager', []],
					default => [],
				});
			} catch (\Throwable) {
			}
			$this->assertSame([$cap], $required, $method . ' must check ' . $cap . ' before any data access');
		}
	}
}
