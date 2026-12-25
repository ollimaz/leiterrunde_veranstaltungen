<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Migration\LimitFamilies;
use PHPUnit\Framework\TestCase;

if (!interface_exists(\OCP\Migration\IRepairStep::class)) {
	eval('namespace OCP\Migration; interface IOutput {} interface IRepairStep { public function getName(); public function run(IOutput $output); }');
}

class LimitFamiliesTest extends TestCase {
	public function testSavedRolesAreChangedOnce(): void {
		$values = ['leiterrunde/role_caps' => '{"events.read":["any"],"families.read":["vorstand","admin"]}'];
		$config = $this->createStub(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(static function (string $app, string $key, string $default = '') use (&$values) {
			return $values["$app/$key"] ?? $default;
		});
		$config->method('setValueString')->willReturnCallback(static function (string $app, string $key, string $value) use (&$values) {
			$values["$app/$key"] = $value;
			return true;
		});
		$step = new LimitFamilies($config);
		$output = $this->createStub(\OCP\Migration\IOutput::class);

		$step->run($output);
		$this->assertSame('{"events.read":["any"],"families.read":["admin"]}', $values['leiterrunde/role_caps']);

		$values['leiterrunde/role_caps'] = '{"families.read":["vorstand","admin"]}'; // given back in the settings
		$step->run($output);
		$this->assertSame('{"families.read":["vorstand","admin"]}', $values['leiterrunde/role_caps']);
	}
}
