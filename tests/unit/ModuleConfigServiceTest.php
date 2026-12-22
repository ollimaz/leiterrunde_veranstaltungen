<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use PHPUnit\Framework\TestCase;

class ModuleConfigServiceTest extends TestCase {
	/** @return array{0: ModuleConfigService, 1: \ArrayObject} */
	private function service(bool $debug = false): array {
		$writes = new \ArrayObject();
		$appConfig = $this->createStub(\OCP\IAppConfig::class);
		$appConfig->method('setValueString')->willReturnCallback(static function (string $app, string $key, string $value) use (&$writes): void {
			$writes[$key] = $value;
		});
		$config = $this->createStub(\OCP\IConfig::class);
		$config->method('getSystemValueBool')->with('debug')->willReturn($debug);
		return [new ModuleConfigService($appConfig, $config), $writes];
	}

	public function testRemoteUrlAcceptsHttps(): void {
		[$service, $writes] = $this->service();
		$service->setRemoteUrl(' https://example.org/wp/ ');
		$this->assertSame('https://example.org/wp/', $writes['remote_url']);
	}

	public function testRemoteUrlRejectsPlainHttpOutsideDebugMode(): void {
		[$service, $writes] = $this->service(false);
		try {
			$service->setRemoteUrl('http://example.org');
			$this->fail('expected rejection');
		} catch (ApiException $e) {
			$this->assertSame(422, $e->getStatus());
		}
		$this->assertArrayNotHasKey('remote_url', $writes);
	}

	public function testRemoteUrlAllowsPlainHttpInDebugMode(): void {
		[$service, $writes] = $this->service(true);
		$service->setRemoteUrl('http://localhost:8080');
		$this->assertSame('http://localhost:8080', $writes['remote_url']);
	}

	public function testRemoteUrlRejectsInvalidUrl(): void {
		[$service] = $this->service();
		$this->expectException(ApiException::class);
		$service->setRemoteUrl('https://');
	}
}
