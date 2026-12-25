<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService as A;
use PHPUnit\Framework\TestCase;

class ActivityGuardServiceTest extends TestCase {
	public function testUserChannelStepsUpToLock(): void {
		$this->assertSame(0, A::cappedStage(A::CHANNEL_USER, 49, 50, 100, 200));
		$this->assertSame(A::STAGE_WATCH, A::cappedStage(A::CHANNEL_USER, 50, 50, 100, 200));
		$this->assertSame(A::STAGE_SLOW, A::cappedStage(A::CHANNEL_USER, 100, 50, 100, 200));
		$this->assertSame(A::STAGE_LOCK, A::cappedStage(A::CHANNEL_USER, 200, 50, 100, 200));
		$this->assertSame(A::STAGE_LOCK, A::cappedStage(A::CHANNEL_USER, 10000, 50, 100, 200));
	}

	public function testWebChannelOnlyWatchesNeverSlowsOrLocks(): void {
		// The shared, parent-facing website channel is only ever watched, so a
		// registration wave with many different families can neither slow nor
		// shut it, whatever the counts.
		$this->assertSame(0, A::cappedStage(A::CHANNEL_WEB, 39, 40, PHP_INT_MAX, PHP_INT_MAX));
		$this->assertSame(A::STAGE_WATCH, A::cappedStage(A::CHANNEL_WEB, 40, 40, PHP_INT_MAX, PHP_INT_MAX));
		$this->assertSame(A::STAGE_WATCH, A::cappedStage(A::CHANNEL_WEB, 100000, 40, PHP_INT_MAX, PHP_INT_MAX));
		// Even with every threshold at 1, the web channel never passes "watch".
		$this->assertSame(A::STAGE_WATCH, A::cappedStage(A::CHANNEL_WEB, 100000, 1, 1, 1));
	}
}
