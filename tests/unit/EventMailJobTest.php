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
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventMailJobTest extends TestCase {
	public function testNewEmailOfTheLeaderReachesTheWebsiteOnce(): void {
		$event = static function (int $id, string $body): Event {
			$e = new Event();
			$e->setId($id);
			$e->setMailConfirmation((string)json_encode(['subject' => 'x', 'body' => $body]));
			return $e;
		};
		$events = $this->createMock(EventMapper::class);
		$events->method('findPublishedWithConfirmation')->willReturn([$event(7, '{leitung mail}'), $event(8, '{ort}')]);
		$marked = [];
		$events->method('markForSync')->willReturnCallback(static function (int $id) use (&$marked): void { $marked[] = $id; });
		$mail = 'a@example.org';
		$context = $this->createStub(MailContext::class);
		$context->method('leaders')->willReturnCallback(static function () use (&$mail): array { return ['leitung mail' => $mail]; });
		$store = [];
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static function (string $k, string $d = '') use (&$store): string { return $store[$k] ?? $d; });
		$config->method('set')->willReturnCallback(static function (string $k, string $v) use (&$store): void { $store[$k] = $v; });

		$job = new EventMailJob($this->createStub(ITimeFactory::class), $this->createStub(EventMailService::class), $context, $config, $events, $this->createStub(LoggerInterface::class));
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);
		$run->invoke($job, null);
		$this->assertSame([7], $marked);
		$mail = 'b@example.org';
		$run->invoke($job, null);
		$this->assertSame([7, 7], $marked);
	}
}
