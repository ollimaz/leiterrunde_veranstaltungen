<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Service\GeocodeService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GeocodeServiceTest extends TestCase {
	private array $requests = [];
	private array $cached = [];
	private array $config = [];

	private function service(string $body): GeocodeService {
		$response = $this->createStub(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$client = $this->createStub(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options) use ($response) {
			$this->requests[] = [$url, $options];
			return $response;
		});
		$clients = $this->createStub(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $default = '') => $this->config[$k] ?? $default);
		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturnCallback(fn ($k) => $this->cached[$k] ?? null);
		$cache->method('set')->willReturnCallback(function ($k, $v) { return (bool)($this->cached[$k] = $v); });
		$caches = $this->createStub(ICacheFactory::class);
		$caches->method('createDistributed')->willReturn($cache);
		return new GeocodeService($clients, $config, $caches, $this->createStub(LoggerInterface::class));
	}

	public function testResultsAreCheckedAndKept(): void {
		$service = $this->service((string)json_encode([
			['lat' => '51.12345678', 'lon' => '8.1', 'display_name' => 'Jugendhof, Weg 1, Ort', 'address' => ['road' => 'Weg', 'house_number' => '1', 'postcode' => '57368', 'village' => 'Ort']],
			['lat' => 'x', 'lon' => '8.1', 'display_name' => 'Kaputt'], 'x',
		]));
		$expected = [['label' => 'Jugendhof, Weg 1, Ort', 'address' => 'Weg 1, 57368 Ort', 'lat' => 51.123457, 'lon' => 8.1]];
		$this->assertSame($expected, $service->search(' Weg 1  Ort '));
		$this->assertSame($expected, $service->search('weg 1 ort'));
		$this->assertCount(1, $this->requests, 'the same question is not asked twice');
		$this->assertSame('Weg 1 Ort', $this->requests[0][1]['query']['q']);
		$this->assertStringContainsString('LeiterrundeVeranstaltungen', $this->requests[0][1]['headers']['User-Agent']);
	}

	public function testItCanBeSwitchedOff(): void {
		$this->config['geocoder_url'] = 'off';
		try {
			$this->service('[]')->search('Weg 1');
			$this->fail('must be off');
		} catch (ApiException $e) {
			$this->assertSame(503, $e->getStatus());
		}
		$this->assertSame([], $this->requests);
	}

	public function testABrokenAnswerIsAnUnderstandableError(): void {
		$this->expectExceptionMessage('The address search does not answer');
		$this->service('<html>')->search('Weg 1');
	}
}
