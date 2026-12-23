<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\FlyerSyncService;
use OCP\Files\File;
use PHPUnit\Framework\TestCase;

class FlyerSyncServiceTest extends TestCase {
	private function flyer(int $fileId, string $status, ?string $approvedContent = null): EventFlyer {
		$f = new EventFlyer();
		$f->setEventId(3);
		$f->setFileId($fileId);
		$f->setFileOwner('storage');
		$f->setStatus($status);
		$f->setApprovedSha256($approvedContent === null ? null : hash('sha256', $approvedContent));
		return $f;
	}

	/**
	 * @param EventFlyer[] $flyers newest first, as the mapper returns them
	 * @param array<int, string> $files content by file id; missing ids are unreadable
	 */
	private function service(array $flyers, array $files): FlyerSyncService {
		$mapper = $this->createMock(EventFlyerMapper::class);
		$mapper->method('findForEvent')->with(3)->willReturn($flyers);
		$storage = $this->createMock(DocumentStorageService::class);
		$storage->method('get')->willReturnCallback(function (string $owner, int $fileId) use ($files): File {
			if (!isset($files[$fileId])) {
				throw new \RuntimeException('missing');
			}
			$file = $this->createMock(File::class);
			$file->method('getSize')->willReturn(strlen($files[$fileId]));
			$file->method('getContent')->willReturn($files[$fileId]);
			return $file;
		});
		return new FlyerSyncService($mapper, $storage);
	}

	public function testOnlyNewestApprovedFlyerIsHandedOut(): void {
		$svc = $this->service([
			$this->flyer(14, EventFlyer::STATUS_PENDING),
			$this->flyer(13, EventFlyer::STATUS_REJECTED),
			$this->flyer(12, EventFlyer::STATUS_APPROVED, '%PDF-new'),
			$this->flyer(11, EventFlyer::STATUS_APPROVED, '%PDF-old'),
		], [14 => '%PDF-pending', 13 => '%PDF-rejected', 12 => '%PDF-new', 11 => '%PDF-old']);

		$this->assertSame([
			'sha256' => hash('sha256', '%PDF-new'),
			'size' => 8,
			'data' => base64_encode('%PDF-new'),
		], $svc->approvedFlyer(3, ''));
	}

	public function testKnownFlyerIsNotSentAgain(): void {
		$sha = hash('sha256', '%PDF-new');
		$svc = $this->service([$this->flyer(12, EventFlyer::STATUS_APPROVED, '%PDF-new')], [12 => '%PDF-new']);

		$this->assertSame(['sha256' => $sha, 'size' => 8], $svc->approvedFlyer(3, $sha));
	}

	public function testNullWithoutApprovedFlyer(): void {
		$svc = $this->service([$this->flyer(14, EventFlyer::STATUS_PENDING)], [14 => '%PDF-pending']);

		$this->assertNull($svc->approvedFlyer(3, ''));
	}

	public function testNullWhenFileIsNotReadable(): void {
		$svc = $this->service([$this->flyer(12, EventFlyer::STATUS_APPROVED, '%PDF-new')], []);

		$this->assertNull($svc->approvedFlyer(3, ''));
	}

	public function testFileChangedAfterApprovalFallsBackToOlderFlyer(): void {
		$svc = $this->service([
			$this->flyer(12, EventFlyer::STATUS_APPROVED, '%PDF-new'),
			$this->flyer(11, EventFlyer::STATUS_APPROVED, '%PDF-old'),
		], [12 => '%PDF-swapped', 11 => '%PDF-old']);

		$this->assertSame(hash('sha256', '%PDF-old'), $svc->approvedFlyer(3, '')['sha256']);
	}

	public function testApprovalWithoutChecksumIsNotHandedOut(): void {
		$svc = $this->service([$this->flyer(12, EventFlyer::STATUS_APPROVED)], [12 => '%PDF-new']);

		$this->assertNull($svc->approvedFlyer(3, ''));
	}

	public function testOversizedFileIsNotRead(): void {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(DocumentStorageService::MAX_BYTES + 1);
		$file->expects($this->never())->method('getContent');
		$mapper = $this->createMock(EventFlyerMapper::class);
		$mapper->method('findForEvent')->willReturn([$this->flyer(12, EventFlyer::STATUS_APPROVED, '%PDF-new')]);
		$storage = $this->createMock(DocumentStorageService::class);
		$storage->method('get')->willReturn($file);

		$this->assertNull((new FlyerSyncService($mapper, $storage))->approvedFlyer(3, ''));
	}
}
