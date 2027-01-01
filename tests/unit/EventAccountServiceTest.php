<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Service\EventAccountService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use PHPUnit\Framework\TestCase;

class EventAccountServiceTest extends TestCase {
	private bool $finance = true;
	private Event $event;
	private EventAccountService $service;

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setStartDate(date('Y-m-d', time() + 5 * 86400));
		$this->event->setFee('20.00');
		$context = $this->createStub(MailContext::class);
		$context->method('hasAccounts')->willReturnCallback(fn () => $this->finance);
		$context->method('account')->willReturnCallback(static fn (?int $id) => $id === 1 ? ['id' => 1] : null);
		$this->service = new EventAccountService($context);
	}

	public function testOnlyEventsThatCostMoneyAreStopped(): void {
		$this->assertTrue($this->service->blocks($this->event));
		$this->event->setBankAccountId(2);
		$this->assertTrue($this->service->blocks($this->event), 'deleted in the finance app');
		$this->event->setBankAccountId(1);
		$this->assertFalse($this->service->blocks($this->event));
		$this->service->require($this->event);
		$this->event->setBankAccountId(null);
		$this->event->setFee('0.00');
		$this->assertFalse($this->service->missing($this->event));
	}

	public function testNobodyIsStoppedWithoutTheFinanceAppOrAfterTheEvent(): void {
		$this->finance = false;
		$this->assertFalse($this->service->blocks($this->event));
		$this->assertTrue($this->service->missing($this->event));
		$this->finance = true;
		$this->event->setStartDate(date('Y-m-d', time() - 5 * 86400));
		$this->assertFalse($this->service->blocks($this->event));
	}

	public function testTheTeamGetsTheReason(): void {
		$this->expectException(ApiException::class);
		$this->service->require($this->event);
	}
}
