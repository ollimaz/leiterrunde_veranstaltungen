<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\BackgroundJob\PhotoReminderJob;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PhotoReminderJobTest extends TestCase {
	/** @var int[] */
	private array $reminded = [];

	private function job(bool $enabled = true): PhotoReminderJob {
		$event = static function (int $id, string $start, ?string $end, ?int $folder, string $status = 'published'): Event {
			$e = new Event();
			$e->setId($id);
			$e->setStartDate($start);
			$e->setEndDate($end);
			$e->setPhotoFolderId($folder);
			$e->setStatus($status);
			return $e;
		};
		$events = $this->createStub(EventMapper::class);
		$events->method('findAll')->willReturn([
			$event(1, '2027-07-01', '2027-07-03', 11),
			$event(2, '2027-07-01', '2027-07-03', null),
			$event(3, '2027-07-02', null, 13),
			$event(4, '2027-08-01', '2027-08-03', 14),
			$event(5, '2027-07-01', '2027-07-03', 15, 'cancelled'),
		]);
		$folders = $this->createStub(EventFolderService::class);
		$folders->method('enabled')->willReturn($enabled);
		$notify = $this->createStub(EventNotifyService::class);
		$notify->method('photosOfTheDay')->willReturnCallback(function (Event $e): void {
			$this->reminded[] = $e->getId();
		});
		$store = [];
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static function (string $k, string $d = '') use (&$store): string { return $store[$k] ?? $d; });
		$config->method('set')->willReturnCallback(static function (string $k, string $v) use (&$store): void { $store[$k] = $v; });
		return new PhotoReminderJob($this->createStub(ITimeFactory::class), $events, $folders, $notify, $config, $this->createStub(LoggerInterface::class));
	}

	public function testOnceEveryEveningOfRunningEventsWithAFolder(): void {
		$job = $this->job();
		$at = function (string $time) use ($job): array {
			$this->reminded = [];
			$job->remind(new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin')));
			return $this->reminded;
		};
		$this->assertSame([], $at('2027-06-30 20:05'), 'the evening before');
		$this->assertSame([], $at('2027-07-01 19:59'));
		$this->assertSame([1], $at('2027-07-01 20:00'));
		$this->assertSame([], $at('2027-07-01 20:10'), 'only once');
		$this->assertSame([], $at('2027-07-02 08:00'));
		$this->assertSame([1, 3], $at('2027-07-02 23:55'));
		$this->assertSame([1], $at('2027-07-03 20:00'), 'the last evening too');
		$this->assertSame([], $at('2027-07-04 20:00'));
	}

	public function testNothingWithoutPhotoFolders(): void {
		$this->job(false)->remind(new \DateTimeImmutable('2027-07-02 20:00'));
		$this->assertSame([], $this->reminded);
	}
}
