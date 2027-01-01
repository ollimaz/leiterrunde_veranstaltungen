<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\BackgroundJob\EventMailJob;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\TeamService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventMailJobTest extends TestCase {
	public function testChangedNamesReachTheWebsiteOnceAndGoAfterTheEvent(): void {
		$open = [7, 8];
		$events = $this->createStub(EventMapper::class);
		$events->method('findPublishedFrom')->willReturnCallback(static function () use (&$open): array {
			return array_map(static function (int $id): Event {
				$e = new Event();
				$e->setId($id);
				return $e;
			}, $open);
		});
		$marked = [];
		$events->method('markForSync')->willReturnCallback(static function (int $id) use (&$marked): void { $marked[] = $id; });
		$state = [7 => 'a', 8 => 'b'];
		$team = $this->createStub(TeamService::class);
		$team->method('state')->willReturnCallback(static function (Event $e) use (&$state): string { return $state[$e->getId()]; });
		$store = [];
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static function (string $k, string $d = '') use (&$store): string { return $store[$k] ?? $d; });
		$config->method('set')->willReturnCallback(static function (string $k, string $v) use (&$store): void { $store[$k] = $v; });

		$job = new EventMailJob($this->createStub(ITimeFactory::class), $this->createStub(EventMailService::class), $this->createStub(MailContext::class), $team, $config, $events, $this->createStub(LoggerInterface::class));
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);
		$run->invoke($job, null);
		$this->assertSame([7, 8], $marked);
		$state[8] = 'c';
		$run->invoke($job, null);
		$this->assertSame([7, 8, 8], $marked);
		$open = [8]; // 7 is over
		$run->invoke($job, null);
		$run->invoke($job, null);
		$this->assertSame([7, 8, 8, 7], $marked);
	}
}
