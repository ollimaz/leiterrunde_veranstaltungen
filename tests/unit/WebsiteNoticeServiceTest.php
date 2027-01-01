<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\WebNotice;
use OCA\LeiterrundeVeranstaltungen\Db\WebNoticeMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\WebsiteNoticeService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebsiteNoticeServiceTest extends TestCase {
	private const NOW = 1800000000;
	/** @var array<int, WebNotice> */
	private array $queue = [];
	private int $nextId = 1;
	/** @var list<array> */
	private array $sent = [];
	private ?array $answer = ['ok' => true, 'ack' => true];
	private array $config = ['remote_url' => 'https://example.org/'];
	private bool $changed = false;

	private function service(): WebsiteNoticeService {
		$queue = $this->createStub(WebNoticeMapper::class);
		$queue->method('insert')->willReturnCallback(function (WebNotice $n): WebNotice {
			$n->setId($this->nextId++);
			return $this->queue[$n->getId()] = $n;
		});
		$queue->method('findOpen')->willReturnCallback(fn (int $limit) => array_slice(array_values($this->queue), 0, $limit));
		$queue->method('countOpen')->willReturnCallback(fn () => count($this->queue));
		$queue->method('deleteIds')->willReturnCallback(function (array $ids): void {
			$this->queue = array_diff_key($this->queue, array_flip($ids));
		});
		$regs = $this->createStub(RegistrationMapper::class);
		$regs->method('findChangedSince')->willReturnCallback(fn () => $this->changed ? [['registration' => null]] : []);
		$client = $this->createStub(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $o): IResponse {
			$this->sent[] = json_decode($o['body'], true);
			if ($this->answer === null) {
				throw new \RuntimeException('unreachable');
			}
			$r = $this->createStub(IResponse::class);
			$r->method('getStatusCode')->willReturn(200);
			$r->method('getBody')->willReturn((string)json_encode($this->answer));
			return $r;
		});
		$clients = $this->createStub(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$settings = $this->createStub(SettingsService::class);
		$settings->method('get')->willReturn('secret');
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $d = '') => $this->config[$k] ?? $d);
		$config->method('set')->willReturnCallback(function (string $k, string $v): void { $this->config[$k] = $v; });
		return new WebsiteNoticeService($queue, $regs, $clients, $settings, $config, $this->createStub(LoggerInterface::class));
	}

	public function testAChangeStaysQueuedUntilTheWebsiteConfirmsIt(): void {
		$s = $this->service();
		$this->answer = null;
		$s->announce(5, null, self::NOW);
		$this->answer = ['message' => 'blocked'];
		$s->announce(5, 'reg-1', self::NOW);
		$this->assertCount(2, $this->queue);
		$this->answer = ['ok' => true, 'ack' => true];
		$s->run(self::NOW + 900);
		$this->assertSame([], $this->queue);
		$this->assertSame(['registrations_changed' => true, 'ack' => true, 'events' => [5], 'deleted_registrations' => ['reg-1']], end($this->sent));
	}

	public function testWithoutChangesTheWebsiteIsOnlyCalledOnceADay(): void {
		$s = $this->service();
		$s->announce(5, null, self::NOW);
		for ($t = 900; $t < 72000; $t += 900) {
			$s->run(self::NOW + $t);
		}
		$this->assertCount(1, $this->sent);
		$s->run(self::NOW + 72900);
		$s->run(self::NOW + 73800);
		$this->assertCount(2, $this->sent, 'sign of life');
		$this->changed = true;
		$s->run(self::NOW + 74700);
		$this->assertCount(3, $this->sent, 'a registration changed without an announcement');
	}

	public function testGivesUpAfterAWeekAndDoesNothingWithoutAWebsite(): void {
		$s = $this->service();
		$this->answer = null;
		$s->announce(5, null, self::NOW);
		$s->run(self::NOW + 6 * 86400);
		$this->assertCount(1, $this->queue);
		$s->run(self::NOW + 8 * 86400);
		$this->assertSame([], $this->queue);
		$n = count($this->sent);
		$this->config['remote_url'] = '';
		$s->announce(5, null, self::NOW);
		$s->run(self::NOW);
		$this->assertSame([$n, []], [count($this->sent), $this->queue]);
	}

	public function testTheDiagnosticPageShowsQueueAndAnswers(): void {
		$s = $this->service();
		$this->answer = null;
		$s->announce(5, 'reg-1', self::NOW);
		$s->run(self::NOW + 900);
		$state = $s->state();
		$this->assertSame([['at' => self::NOW + 900, 'ok' => false, 'code' => 0, 'changes' => 1, 'times' => 2]], $state['log'], 'one line for an outage');
		$this->assertSame(['id' => 1, 'event_id' => 5, 'deleted' => true, 'created_at' => self::NOW, 'until' => self::NOW + 7 * 86400], $state['open'][0]);
		$this->assertStringNotContainsString('reg-1', (string)json_encode($state));
		$this->answer = ['ok' => true];
		for ($i = 1; $i <= 30; $i++) {
			$s->test(self::NOW + 900 + $i);
		}
		$state = $s->state();
		$this->assertSame([20, true, [], self::NOW + 930], [count($state['log']), $state['log'][0]['ok'], $state['open'], $state['confirmed_at']]);
	}
}
