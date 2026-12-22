<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Controller\Api\SyncController;
use PHPUnit\Framework\TestCase;

class SyncControllerBruteForceTest extends TestCase {
	public function testSyncEndpointHasDistinctBruteForceActionsForFamilyVerification(): void {
		$method = new \ReflectionMethod(SyncController::class, 'index');
		$actions = [];
		foreach ($method->getAttributes(\OCP\AppFramework\Http\Attribute\BruteForceProtection::class) as $attribute) {
			$actions[] = $attribute->getArguments()['action'] ?? null;
		}
		$this->assertContains('leiterrunde_sync', $actions);
		$this->assertContains('leiterrunde_lookup', $actions);
		$this->assertContains('leiterrunde_family_verify', $actions);
	}
}
