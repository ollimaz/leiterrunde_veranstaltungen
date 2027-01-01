<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\FlyerSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\RegistrationSyncService;
use PHPUnit\Framework\TestCase;

/** Start, pause, ticket types and member numbers with real services and in-memory mappers. */
class TicketRegistrationTest extends TestCase {
	private Event $event;
	/** @var Registration[] */
	private array $regs = [];
	/** @var array<int, MembershipVerification> */
	private array $memberRows = [];
	/** @var array<int, string> price per registration id */
	private array $claims = [];
	private ?int $guardianUsed = null;
	/** What the families' records say about the next registration. */
	private array $sameFamily = ['guardians' => [], 'children' => []];
	private RegistrationSyncService $sync;
	/** @var int[] registrations the team was told about */
	private array $notified = [];
	private MembershipService $memberships;

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setId(3);
		$this->event->setTitle('Zeltlager');
		$this->event->setStartDate('2027-07-01');
		$this->event->setFee('80');
		$this->event->setTickets('[{"id":"sibling","label":"","price":"60.00"},{"id":"member","label":"","price":"45.00"}]');

		$events = $this->createMock(EventMapper::class);
		$events->method('findByRemoteId')->willReturn($this->event);
		$events->method('find')->willReturn($this->event);

		$regs = $this->createMock(RegistrationMapper::class);
		$regs->method('insert')->willReturnCallback(function (Registration $r) {
			$r->setId(count($this->regs) + 1);
			return $this->regs[] = $r;
		});
		$regs->method('update')->willReturnArgument(0);
		$filter = fn (callable $f) => array_values(array_filter($this->regs, $f));
		$regs->method('findByRemote')->willReturnCallback(fn ($e, $id) => $filter(fn ($r) => $r->getRemoteRegId() === $id)[0] ?? null);
		$regs->method('findForBooking')->willReturnCallback(fn ($e, $b) => $filter(fn ($r) => $r->getBookingId() === $b));
		$regs->method('findForEvent')->willReturnCallback(fn () => array_reverse($this->regs));
		$events->method('locked')->willReturnCallback(function ($id, callable $fn) {
			$this->locks++;
			return $fn();
		});
		$regs->method('findForGuardian')->willReturnCallback(fn ($g) => $filter(fn ($r) => $r->getGuardianId() === $g));
		$regs->method('findForChild')->willReturnCallback(fn ($c) => $filter(fn ($r) => $r->getChildId() === $c));

		$memberMapper = $this->createMock(MembershipVerificationMapper::class);
		$memberMapper->method('findForChild')->willReturnCallback(fn ($c) => $this->memberRows[$c] ?? null);
		$store = function (MembershipVerification $m) {
			$m->setId($m->getChildId());
			return $this->memberRows[$m->getChildId()] = $m;
		};
		$memberMapper->method('insert')->willReturnCallback($store);
		$memberMapper->method('update')->willReturnCallback($store);
		$memberMapper->method('findVerifiedByList')->willReturnCallback(fn () => array_values(array_filter(
			$this->memberRows, fn ($m) => $m->getVerifiedBy() === MembershipVerification::VERIFIED_BY_LIST)));

		$provider = $this->createMock(IObligationProvider::class);
		$provider->method('ensure')->willReturnCallback(function (...$a) {
			$this->claims[$a[5]] = $a[3];
			return 500 + $a[5];
		});
		$modules = $this->createMock(ModuleRegistry::class);
		$modules->method('provider')->willReturn($provider);

		$families = $this->createMock(FamilyService::class);
		$families->method('peekChild')->willReturnCallback(fn (array $reg) => ['child_id' => null, 'guardian_id' => null] + $reg['child']);
		$families->method('sameFamily')->willReturnCallback(fn () => $this->sameFamily);
		$families->method('resolveFamily')->willReturnCallback(function (array $reg, $end, $now, $guardianId) {
			$this->guardianUsed = $guardianId;
			$c = new Child();
			$c->setId(100 + count($this->regs));
			$g = new Guardian();
			$g->setId($guardianId ?? 900 + count($this->regs));
			return ['child' => $c, 'guardian' => $g, 'email_match' => false, 'merge_token' => null];
		});

		$audit = $this->createMock(AuditService::class);
		$approval = new RegistrationApprovalService($regs, $events, $this->createMock(PresaleAccessMapper::class), $memberMapper,
			$modules, $audit, $this->createStub(\Psr\Log\LoggerInterface::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class));
		$config = $this->createMock(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn ($k, $d = '') => $k === 'membership_groups' ? "Partnerverein\nKLJB" : $d);
		$this->memberships = new MembershipService($memberMapper, $config, $audit, $approval,
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class));
		$list = $this->createMock(MemberListService::class);
		$list->method('check')->willReturnCallback(fn ($n, $f) => $n === '123' && $f === 'Mia');
		$notify = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService::class);
		$notify->method('registered')->willReturnCallback(function ($r): void {
			$this->notified[] = $r->getId();
		});
		$this->sync = new RegistrationSyncService($events, $regs, $modules, $families, $approval, $this->memberships,
			$this->createMock(FlyerSyncService::class), $list,
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\FamilyProfileService::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService::class),
			$this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService::class),
			$notify, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ConsentService::class));
	}

	private function register(array $extra = [], string $first = 'Mia'): array {
		static $n = 0;
		return $this->sync->handleV2(['action' => 'registration', 'registration' => $extra + [
			'id' => 'r' . ++$n, 'event_id' => 'x', 'name' => $first . ' Test',
			'child' => ['first_name' => $first, 'last_name' => 'Test', 'birthdate' => '2014-03-02'],
		]]);
	}

	public function testTheTeamHearsOnceAboutANewRegistration(): void {
		$this->register(['id' => 'same']);
		$this->register(['id' => 'same', 'phone' => '0221 1']);
		$this->assertSame([1], $this->notified);
	}

	private int $locks = 0;

	private function assertRefused(int $status, array $extra): void {
		$before = count($this->regs);
		try {
			$this->register($extra);
			$this->fail('registration should have been refused');
		} catch (ApiException $e) {
			$this->assertSame($status, $e->getStatus());
		}
		$this->assertCount($before, $this->regs);
	}

	public function testRegularTicketCostsTheFee(): void {
		$r = $this->register();
		$this->assertSame(['active', 'regular', 80.0], [$r['status'], $r['ticket'], $r['price']]);
		$this->assertSame([1 => '80.00'], $this->claims);
	}

	public function testLaterFeeChangeKeepsTheAgreedPrice(): void {
		$this->register();
		$this->event->setFee('99');
		$this->assertSame(80.0, RegistrationApprovalService::price($this->event, $this->regs[0]));
	}

	public function testClosedBeforeStart(): void {
		$this->event->setRegStartAt(time() + 60);
		$this->assertRefused(409, []);
		$this->event->setRegStartAt(time() - 60);
		$this->assertSame('active', $this->register()['status']);
	}

	public function testPauseStopsNewRegistrationsButKeepsDelayedOnes(): void {
		$this->event->setRegPausedAt(time() - 600);
		$this->assertRefused(409, []);
		$this->assertRefused(409, ['accepted_at' => time() - 60]);
		$this->assertRefused(409, ['accepted_at' => time() + 9999]);
		$this->assertSame('active', $this->register(['accepted_at' => time() - 900])['status']);
		$this->event->setRegPausedAt(time() - 30 * 86400);
		$this->assertRefused(409, ['accepted_at' => time() - 40 * 86400]);
	}

	public function testSwitchedOffRefusesNewRegistrationsButKeepsDelayedOnes(): void {
		$this->event->setRegOffAt(time() - 600);
		$this->assertRefused(409, []);
		$this->assertSame('active', $this->register(['accepted_at' => time() - 900])['status']);
	}

	public function testSiblingTicketNeedsASiblingAndSharesTheFamily(): void {
		$this->assertRefused(422, ['ticket' => 'sibling', 'booking_id' => 'b1']);
		$this->register(['booking_id' => 'b1']);
		$this->assertRefused(422, ['ticket' => 'sibling', 'booking_id' => 'b2']);
		$r = $this->register(['ticket' => 'sibling', 'booking_id' => 'b1'], 'Tom');
		$this->assertSame(['active', 60.0], [$r['status'], $r['price']]);
		$this->assertSame($this->regs[0]->getGuardianId(), $this->guardianUsed);
		$this->regs[0]->setStatus('cancelled');
		$this->regs[1]->setStatus('cancelled');
		$this->assertRefused(422, ['ticket' => 'sibling', 'booking_id' => 'b1']);
	}

	public function testLaterSiblingGetsTheSiblingPrice(): void {
		$this->register(['booking_id' => 'b1']);
		$this->sameFamily = ['guardians' => [$this->regs[0]->getGuardianId()], 'children' => []];
		$r = $this->register(['booking_id' => 'b2'], 'Tom');
		$this->assertSame(['sibling', 60.0, '60.00'], [$r['ticket'], $r['price'], $this->claims[2]]);
		$this->assertSame('80.00', $this->claims[1], 'the first child keeps its price');

		// A cheaper member price stays, a ticket chosen by the family too.
		$this->assertSame('member', $this->register(['ticket' => 'member', 'member_number' => '123'])['ticket']);
		$this->event->setTickets('[{"id":"sibling","label":"","price":"60.00"},{"id":"member","label":"","price":"70.00"},{"id":"t12345678","label":"Tagesgast","price":"75.00"}]');
		$this->assertSame('sibling', $this->register(['ticket' => 'member', 'member_number' => '123'])['ticket']);
		$this->assertSame('t12345678', $this->register(['ticket' => 't12345678'], 'Lea')['ticket']);
		$this->event->setTickets('[{"id":"sibling","label":"","price":"90.00"}]');
		$this->assertSame('regular', $this->register([], 'Lea')['ticket'], 'never more expensive');
		$this->event->setTickets(null);
		$this->assertSame('regular', $this->register([], 'Ben')['ticket']);
	}

	public function testNoSiblingPriceForTheSameChildOrAfterCancelling(): void {
		$this->register();
		$this->sameFamily = ['guardians' => [$this->regs[0]->getGuardianId()], 'children' => [$this->regs[0]->getChildId()]];
		$this->assertSame('regular', $this->register()['ticket'], 'the same child again');
		$this->sameFamily['children'] = [];
		$this->regs[0]->setStatus('cancelled');
		$this->assertSame('regular', $this->register([], 'Tom')['ticket']);
	}

	public function testFullEventPutsFurtherRegistrationsOnTheWaitingList(): void {
		$this->event->setCapacity(2);
		$a = $this->register(['booking_id' => 'b1']);
		$this->assertSame(['active', false, ['free' => 1, 'waitlist' => false]], [$a['status'], $a['waitlisted'], $a['places']]);
		$b = $this->register(['booking_id' => 'b2']);
		$this->assertSame(['active', ['free' => 0, 'waitlist' => true]], [$b['status'], $b['places']]);
		$c = $this->register(['booking_id' => 'b2', 'ticket' => 'sibling'], 'Tom');
		// "pending" keeps older plugins from promising a place.
		$this->assertSame(['pending', true, null], [$c['status'], $c['waitlisted'], $c['payment_ref']]);
		$this->assertSame('waitlisted', $this->regs[2]->getStatus());
		$this->assertSame([1, 2], array_keys($this->claims), 'no payment claim on the waiting list');
		$this->assertSame(3, $this->locks);

		// A place becomes free: whoever comes now does not overtake the waiting list.
		$this->regs[0]->setStatus('cancelled');
		$this->assertTrue($this->register()['waitlisted']);
	}

	public function testMemberClaimHoldsAPlaceUntilItIsDecided(): void {
		$this->event->setCapacity(1);
		$claim = ['ticket' => 'member', 'member_number' => '9', 'membership_group' => 'KLJB'];
		$a = $this->register($claim);
		$this->assertSame(['pending', false, true], [$a['status'], $a['waitlisted'], $a['awaiting_membership']]);
		$b = $this->register($claim, 'Tom');
		$this->assertSame([true, true], [$b['waitlisted'], $b['awaiting_membership']]);

		$this->memberships->reject($this->memberRows[$this->regs[1]->getChildId()], 'team');
		$this->assertSame(['waitlisted', 'regular'], [$this->regs[1]->getStatus(), $this->regs[1]->getTicketId()]);
		$this->memberships->reject($this->memberRows[$this->regs[0]->getChildId()], 'team');
		$this->assertSame(['active', 'regular'], [$this->regs[0]->getStatus(), $this->regs[0]->getTicketId()]);
	}

	public function testUnknownTicket(): void {
		$this->assertRefused(422, ['ticket' => 't00000000']);
		$this->event->setTickets(null);
		$this->assertRefused(422, ['ticket' => 'member', 'member_number' => '123']);
	}

	public function testListedNumberGivesMemberPriceAndPresale(): void {
		$this->event->setPresaleEnabled(true);
		$this->event->setPresaleUntil(date('Y-m-d', time() + 86400));
		$this->assertRefused(422, ['ticket' => 'member']);
		$this->assertRefused(422, ['ticket' => 'member', 'member_number' => '999']);
		$this->assertRefused(422, ['member_number' => '999']);
		$this->assertSame('pending', $this->register()['status']);
		$r = $this->register(['ticket' => 'member', 'member_number' => '123']);
		$this->assertSame(['active', 45.0, 'verified', true, false], [$r['status'], $r['price'], $r['membership_claim'], $r['presale_access'], $r['awaiting_membership']]);
	}

	public function testPartnerMemberWaitsForConfirmation(): void {
		$r = $this->register(['ticket' => 'member', 'member_number' => 'P-1', 'membership_group' => 'Partnerverein']);
		$this->assertSame(['pending', 45.0, 'pending', true], [$r['status'], $r['price'], $r['membership_claim'], $r['awaiting_membership']]);
		$this->assertSame([], $this->claims);
		$row = reset($this->memberRows);
		$this->assertSame('P-1', $row->getMemberNumber());
		$this->memberships->verify($row, 'olli');
		$this->assertSame('active', $this->regs[0]->getStatus());
		$this->assertSame([1 => '45.00'], $this->claims);
	}

	public function testRejectedPartnerMemberPaysTheRegularPrice(): void {
		$this->register(['ticket' => 'member', 'member_number' => 'P-1', 'membership_group' => 'KLJB', 'booking_id' => 'b1']);
		$this->memberships->reject(reset($this->memberRows), 'olli');
		$this->assertSame(['active', 'regular'], [$this->regs[0]->getStatus(), $this->regs[0]->getTicketId()]);
		$this->assertSame([1 => '80.00'], $this->claims);

		$this->register(['ticket' => 'member', 'member_number' => 'P-2', 'membership_group' => 'KLJB', 'booking_id' => 'b1'], 'Tom');
		$this->memberships->reject(end($this->memberRows), 'olli');
		$this->assertSame('sibling', $this->regs[1]->getTicketId());
		$this->assertSame('60.00', $this->claims[2]);
	}

	public function testRejectionDuringPresaleStaysPending(): void {
		$this->event->setPresaleEnabled(true);
		$this->event->setPresaleUntil(date('Y-m-d', time() + 86400));
		$this->register(['ticket' => 'member', 'member_number' => 'P-1', 'membership_group' => 'KLJB']);
		$this->memberships->reject(reset($this->memberRows), 'olli');
		$this->assertSame(['pending', 'regular'], [$this->regs[0]->getStatus(), $this->regs[0]->getTicketId()]);
		$this->assertSame([], $this->claims);
	}

	public function testTheFamilyLearnsWhyTheMembershipWasRejected(): void {
		$this->event->setPresaleEnabled(true);
		$this->event->setPresaleUntil(date('Y-m-d', time() + 86400));
		$this->register(['member_number' => 'P-1', 'membership_group' => 'KLJB']);
		$r = $this->regs[0];
		$status = function () use ($r): array {
			$info = new \ReflectionMethod(RegistrationSyncService::class, 'reasonInfo');
			return $info->invoke(null, $r);
		};
		$this->assertSame(['cancel_reason' => null, 'declined' => false, 'membership_rejection' => null], $status());
		$row = reset($this->memberRows);
		$this->memberships->reject($row, 'olli', null, "  Nummer\r\nunbekannt\0 ");
		$this->assertSame('Nummer' . "\n" . 'unbekannt', $row->getRejectReason());
		$this->assertSame(['pending', 'regular'], [$r->getStatus(), $r->getTicketId()], 'also without the member ticket');
		$this->assertSame($row->getRejectReason(), $status()['membership_rejection']['reason']);
		$this->assertGreaterThan(0, $status()['membership_rejection']['at']);

		$this->memberships->verify($row, 'olli');
		$this->assertNull($row->getRejectReason());
		$this->assertSame(['active', null], [$r->getStatus(), $status()['membership_rejection']], 'decided again');
	}

	public function testTooLongReasonRejectsNothing(): void {
		$this->event->setConfirmation('manual');
		$this->register(['ticket' => 'member', 'member_number' => 'P-1', 'membership_group' => 'KLJB']);
		$row = reset($this->memberRows);
		try {
			$this->memberships->reject($row, 'olli', null, str_repeat('ä', 501));
			$this->fail('too long');
		} catch (ApiException $e) {
			$this->assertSame(422, $e->getStatus());
		}
		$this->assertSame(['pending', 'member'], [$row->getStatus(), $this->regs[0]->getTicketId()]);
	}

	public function testChangedNumberKeepsTheMembership(): void {
		$this->register(['member_number' => '123']);
		$row = reset($this->memberRows);
		$this->memberships->changeNumber($row, ' 0123 ', 'olli', true);
		$this->assertSame(['0123', MembershipVerification::VERIFIED_BY_LIST], [$row->getMemberNumber(), $row->getVerifiedBy()]);
		$this->memberships->changeNumber($row, '555', 'olli', false);
		$this->assertSame(['555', 'olli', 'verified'], [$row->getMemberNumber(), $row->getVerifiedBy(), $row->getStatus()]);
		$this->assertSame(0, $this->memberships->revokeListed(fn ($n) => false), 'the next import does not end it');
		$this->memberships->changeNumber($row, '', 'olli', false);
		$this->assertNull($row->getMemberNumber());
		$this->expectException(ApiException::class);
		$this->memberships->changeNumber($row, str_repeat('1', 51), 'olli', false);
	}

	public function testUnknownPartnerIsRefused(): void {
		$this->assertRefused(422, ['ticket' => 'member', 'member_number' => '1', 'membership_group' => 'Erfunden']);
		$this->assertRefused(422, ['ticket' => 'member', 'member_number' => '1', 'membership_group' => '@own']);
	}

	public function testLeavingTheListEndsOnlyListMemberships(): void {
		$this->register(['member_number' => '123']);
		$this->assertSame(0, $this->memberships->revokeListed(fn ($n) => $n === '123'));
		$this->assertSame(1, $this->memberships->revokeListed(fn ($n) => false));
		$this->assertSame('revoked', reset($this->memberRows)->getStatus());
	}

	public function testMemberCheckAnswersOnlyYesOrNo(): void {
		$ask = fn (string $n) => $this->sync->handleV2(['action' => 'member_check', 'member' => ['number' => $n, 'first_name' => 'Mia', 'last_name' => 'Test']]);
		$this->assertSame(['valid' => true], $ask('123'));
		$this->assertSame(['valid' => false], $ask('124'));
	}
}
