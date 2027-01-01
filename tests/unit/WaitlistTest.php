<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Service\EventAccountService;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WaitlistTest extends TestCase {
	private const DURING = '2027-01-01 12:00:00';
	private const AFTER = '2027-01-02 12:00:00';

	private Event $event;
	/** @var Registration[] */
	private array $regs = [];
	/** Children with pre-sale access. */
	private array $access = [];
	private bool $noAccount = false;
	private RegistrationApprovalService $service;

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setId(3);
		$this->event->setCapacity(2);
		$this->event->setPresaleEnabled(true);
		$this->event->setPresaleUntil('2027-01-01');
		$regs = $this->createStub(RegistrationMapper::class);
		$regs->method('findForEvent')->willReturnCallback(fn () => array_reverse($this->regs));
		$regs->method('findPendingDue')->willReturnCallback(fn () => array_values(array_filter($this->regs, fn ($r) => $r->getStatus() === 'pending')));
		$regs->method('update')->willReturnArgument(0);
		$events = $this->createStub(EventMapper::class);
		$events->method('find')->willReturn($this->event);
		$events->method('locked')->willReturnCallback(static fn ($id, callable $fn) => $fn());
		$access = $this->createStub(PresaleAccessMapper::class);
		$access->method('findActive')->willReturnCallback(fn ($e, $child) => in_array($child, $this->access, true) ? new PresaleAccess() : null);
		$account = $this->createStub(EventAccountService::class);
		$account->method('blocks')->willReturnCallback(fn () => $this->noAccount);
		$account->method('require')->willReturnCallback(fn () => $this->noAccount ? throw new ApiException('no account', 409) : null);
		$this->service = new RegistrationApprovalService($regs, $events, $access, $this->createStub(MembershipVerificationMapper::class),
			$this->createStub(ModuleRegistry::class), $this->createStub(AuditService::class), $this->createStub(LoggerInterface::class), $account);
	}

	private function register(string $when, bool $access = false): Registration {
		$r = new Registration();
		$id = count($this->regs) + 1;
		$r->setEventId(3);
		$r->setChildId($id);
		if ($access) {
			$this->access[] = $id;
		}
		$this->service->applySyncStatus($r, $this->event, null, true, strtotime($when));
		$r->setId($id);
		return $this->regs[] = $r;
	}

	private function states(): array {
		return array_map(static fn ($r) => $r->getStatus(), $this->regs);
	}

	public function testManualConfirmationLeavesEveryDecisionToTheTeam(): void {
		$this->event->setConfirmation(Event::CONFIRM_MANUAL);
		$member = $this->register(self::DURING, true);
		$this->register(self::AFTER);
		$late = $this->register(self::AFTER);
		$this->assertSame(['pending', 'pending', 'waitlisted'], $this->states(), 'open registrations hold their place');
		$this->assertSame([], $this->service->approveDue(strtotime(self::AFTER)));
		$this->assertSame([], $this->service->activatePendingForChild($this->event, 1));
		$this->assertSame([], $this->service->activatePendingForChildGlobal(1));
		$this->service->applySyncStatus($member, $this->event, 'active', false, strtotime(self::AFTER));
		$this->assertSame(['pending', 'pending', 'waitlisted'], $this->states(), 'the form cannot confirm either');
		$this->service->activate($member, $this->event);
		$this->service->activate($late, $this->event);
		$this->assertSame(['active', 'pending', 'active'], $this->states());

		$this->event->setConfirmation(Event::CONFIRM_AUTO);
		$this->service->approveDue(strtotime(self::AFTER));
		$this->assertNotSame('pending', $this->regs[1]->getStatus(), 'back to automatic: open ones are decided');
	}

	public function testNobodyIsConfirmedWithoutABankAccount(): void {
		$this->event->setCapacity(3);
		$before = $this->register(self::DURING, true);
		$this->noAccount = true;
		$member = $this->register(self::DURING, true);
		$other = $this->register(self::DURING);
		$this->assertSame(['active', 'pending', 'pending'], $this->states(), 'registering still works, confirmed ones stay');
		$this->assertSame([], $this->service->approveDue(strtotime(self::AFTER)));
		$this->assertSame([], $this->service->activatePendingForChildGlobal(2));
		$this->assertSame([], $this->service->approveWaiting($this->event, strtotime(self::DURING)));
		$this->service->applySyncStatus($member, $this->event, 'active', false, strtotime(self::DURING));
		$this->service->activate($before, $this->event);
		try {
			$this->service->activate($member, $this->event);
			$this->fail('The team cannot confirm either');
		} catch (ApiException $e) {
			$this->assertSame(409, $e->getCode() ?: 409);
		}
		$this->assertSame(['active', 'pending', 'pending'], $this->states());

		$this->noAccount = false;
		$this->event->setRemoteId('evt-1');
		$this->event->setSyncPending(true);
		$this->assertSame([], $this->service->approveWaiting($this->event, strtotime(self::DURING)), 'the website has to know the account first');
		$this->event->setSyncPending(false);
		$this->assertSame([2], $this->service->approveWaiting($this->event, strtotime(self::DURING)), 'the pre-sale still counts');
		$this->assertSame('pending', $other->getStatus());
		$this->assertSame([3], $this->service->approveWaiting($this->event, strtotime(self::AFTER)));
	}

	public function testMembersComeFirstDuringThePresaleAndTheRestIsSharedInOrder(): void {
		$this->register(self::DURING);
		$this->register(self::DURING);
		$this->register(self::DURING);
		$this->register(self::DURING, true);
		$this->assertSame(['pending', 'pending', 'pending', 'active'], $this->states());
		$this->assertSame(['free' => 1, 'waitlist' => false], $this->service->places($this->event, strtotime(self::DURING)));

		// The pre-sale is over but the job has not run yet: nobody overtakes.
		$this->assertSame('waitlisted', $this->register(self::AFTER)->getStatus());
		$this->assertSame([1], $this->service->approveDue(strtotime(self::AFTER)));
		$this->assertSame(['active', 'waitlisted', 'waitlisted', 'active', 'waitlisted'], $this->states());
		$this->assertSame([], $this->service->approveDue(strtotime(self::AFTER)));
	}

	public function testFullDuringThePresale(): void {
		$this->register(self::DURING, true);
		$this->register(self::DURING, true);
		$this->assertSame('waitlisted', $this->register(self::DURING, true)->getStatus());
		$this->assertSame('waitlisted', $this->register(self::DURING)->getStatus());
	}

	public function testTheTeamDecidesWhoMovesUp(): void {
		foreach ([1, 2, 3, 4] as $_) {
			$this->register(self::AFTER);
		}
		$this->event->setCapacity(3);
		$this->assertSame(['active', 'active', 'waitlisted', 'waitlisted'], $this->states());
		$this->assertSame(['free' => 0, 'waitlist' => true], $this->service->places($this->event, strtotime(self::AFTER)));
		$this->service->activate($this->regs[3], $this->event);
		$this->assertSame('active', $this->regs[3]->getStatus());
	}

	public function testTheWebsiteCannotLeaveTheWaitingList(): void {
		$this->event->setCapacity(1);
		$this->register(self::AFTER);
		$r = $this->register(self::AFTER);
		$this->service->applySyncStatus($r, $this->event, 'active', false, strtotime(self::AFTER));
		$this->assertSame('waitlisted', $r->getStatus());
		$this->service->applySyncStatus($r, $this->event, 'cancelled', false);
		$this->assertSame('cancelled', $r->getStatus());
		$this->service->applySyncStatus($r, $this->event, 'active', false, strtotime(self::AFTER));
		$this->assertSame('waitlisted', $r->getStatus());
	}

	public function testNoLimitWithoutCapacity(): void {
		$this->event->setCapacity(null);
		foreach ([1, 2, 3] as $_) {
			$this->assertSame('active', $this->register(self::AFTER)->getStatus());
		}
		$this->assertSame(['free' => null, 'waitlist' => false], $this->service->places($this->event));
	}
}
