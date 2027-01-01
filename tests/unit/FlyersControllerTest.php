<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Controller\Api\FlyersController;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCP\Files\File;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FlyersControllerTest extends TestCase {
	private function flyer(string $status, ?string $sha256 = null): EventFlyer {
		$f = new EventFlyer();
		$f->setId(5);
		$f->setFileId(12);
		$f->setFileOwner('storage');
		$f->setStatus($status);
		$f->setApprovedSha256($sha256);
		return $f;
	}

	private function controller(EventFlyer $flyer, string $content, bool $expectUpdate): FlyersController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('reviewer');
		$perm = $this->createStub(PermissionService::class);
		$perm->method('requireLoggedIn')->willReturn($user);
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')->willReturn('');
		$file = $this->createStub(File::class);
		$file->method('getSize')->willReturn(strlen($content));
		$file->method('getContent')->willReturn($content);
		$storage = $this->createStub(DocumentStorageService::class);
		$storage->method('get')->willReturn($file);
		$mapper = $this->createMock(EventFlyerMapper::class);
		$mapper->method('find')->willReturn($flyer);
		$mapper->expects($expectUpdate ? $this->once() : $this->never())->method('update')->willReturnArgument(0);
		return new FlyersController(
			$request, $this->createStub(LoggerInterface::class), $perm, $mapper,
			$this->createStub(EventMapper::class), $storage, $this->createStub(AuditService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
		);
	}

	public function testApproveStoresChecksumOfReviewedContent(): void {
		$flyer = $this->flyer(EventFlyer::STATUS_PENDING);
		$this->controller($flyer, '%PDF-1.7 flyer', true)->approve(5);

		$this->assertSame(EventFlyer::STATUS_APPROVED, $flyer->getStatus());
		$this->assertSame(hash('sha256', '%PDF-1.7 flyer'), $flyer->getApprovedSha256());
	}

	public function testApprovedFlyerWithoutChecksumCanBeApprovedAgain(): void {
		$flyer = $this->flyer(EventFlyer::STATUS_APPROVED);
		$this->controller($flyer, '%PDF-1.7 flyer', true)->approve(5);

		$this->assertSame(hash('sha256', '%PDF-1.7 flyer'), $flyer->getApprovedSha256());
	}

	public function testRejectClearsChecksum(): void {
		$flyer = $this->flyer(EventFlyer::STATUS_APPROVED, str_repeat('a', 64));
		$this->controller($flyer, '%PDF-1.7 flyer', true)->reject(5);

		$this->assertSame(EventFlyer::STATUS_REJECTED, $flyer->getStatus());
		$this->assertNull($flyer->getApprovedSha256());
	}

	public function testApproveRefusesNonPdfContent(): void {
		$flyer = $this->flyer(EventFlyer::STATUS_PENDING);
		try {
			$this->controller($flyer, '<html>', false)->approve(5);
		} catch (\Throwable) {
			// error-response rendering needs the NC container
		}
		$this->assertSame(EventFlyer::STATUS_PENDING, $flyer->getStatus());
		$this->assertNull($flyer->getApprovedSha256());
	}
}
