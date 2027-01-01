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
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\ManualRegistrationService;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use PHPUnit\Framework\TestCase;

/** Registrations entered by the team, with real services and in-memory mappers that can be rolled back. */
class ManualRegistrationTest extends TestCase {
	private const NOW = 1798200000; // 2026-12-25

	private Event $event;
	/** @var array<string, array<int, object>> */
	private array $db = ['child' => [], 'guardian' => [], 'reg' => [], 'member' => []];
	/** @var array<int, string> amount per registration */
	private array $claims = [];
	private int $announced = 0;
	private ?bool $websiteKnows = true;
	private ManualRegistrationService $service;

	protected function setUp(): void {
		$this->event = new Event();
		$this->event->setId(3);
		$this->event->setTitle('Zeltlager');
		$this->event->setStartDate('2027-07-01');
		$this->event->setEndDate('2027-07-10');
		$this->event->setFee('80');
		$this->event->setRemoteId('evt3');
		$this->event->setTickets('[{"id":"sibling","label":"","price":"60.00"},{"id":"member","label":"","price":"45.00"}]');
		$this->event->setRegFields('[{"key":"allergien","label":"Allergien","type":"text","required":true},{"key":"schwimmt","label":"Kann schwimmen","type":"checkbox"},{"key":"shirt","label":"T-Shirt","type":"select","options":["S","M"]}]');

		$insert = fn (string $t) => function ($o) use ($t) {
			$o->setId($this->db[$t] === [] ? 1 : max(array_keys($this->db[$t])) + 1);
			return $this->db[$t][$o->getId()] = $o;
		};
		$where = fn (string $t, callable $f) => array_values(array_filter($this->db[$t], $f));
		$find = fn (string $t) => fn (int $id) => $this->db[$t][$id];

		$events = $this->createStub(EventMapper::class);
		$events->method('find')->willReturn($this->event);
		$events->method('locked')->willReturnCallback(function (int $id, callable $fn) {
			$before = array_map(static fn (array $t) => array_map(static fn ($o) => clone $o, $t), $this->db);
			$claims = $this->claims;
			try {
				return $fn();
			} catch (\Throwable $e) {
				[$this->db, $this->claims] = [$before, $claims];
				throw $e;
			}
		});
		$regs = $this->createStub(RegistrationMapper::class);
		$regs->method('insert')->willReturnCallback($insert('reg'));
		$regs->method('update')->willReturnArgument(0);
		$regs->method('findForEvent')->willReturnCallback(fn () => array_reverse(array_values($this->db['reg'])));
		$regs->method('findForBooking')->willReturnCallback(fn ($e, $b) => $where('reg', static fn ($r) => $r->getBookingId() === $b));
		$regs->method('findForGuardian')->willReturnCallback(fn ($g) => $where('reg', static fn ($r) => $r->getGuardianId() === $g));
		$regs->method('findForChild')->willReturnCallback(fn ($c) => $where('reg', static fn ($r) => $r->getChildId() === $c));
		$children = $this->createStub(ChildMapper::class);
		$children->method('insert')->willReturnCallback($insert('child'));
		$children->method('update')->willReturnArgument(0);
		$children->method('find')->willReturnCallback($find('child'));
		$children->method('findByIds')->willReturnCallback(fn (array $ids) => $where('child', static fn ($c) => in_array($c->getId(), $ids, true)));
		$children->method('findForGuardian')->willReturnCallback(fn ($g) => $where('child', static fn ($c) => $c->getGuardianId() === $g));
		$children->method('findByLookup')->willReturnCallback(fn ($n, $b) => $where('child', static fn ($c) => $c->getNameNorm() === $n && $c->getBirthdate() === $b));
		$guardians = $this->createStub(GuardianMapper::class);
		$guardians->method('insert')->willReturnCallback($insert('guardian'));
		$guardians->method('update')->willReturnArgument(0);
		$guardians->method('find')->willReturnCallback($find('guardian'));
		$guardians->method('findByIds')->willReturnCallback(fn (array $ids) => $where('guardian', static fn ($g) => in_array($g->getId(), $ids, true)));
		$guardians->method('findAllByEmail')->willReturnCallback(fn ($m) => $where('guardian', static fn ($g) => strcasecmp((string)$g->getEmail(), $m) === 0));
		$members = $this->createStub(MembershipVerificationMapper::class);
		$members->method('insert')->willReturnCallback($insert('member'));
		$members->method('update')->willReturnArgument(0);
		$members->method('findForChild')->willReturnCallback(fn ($c) => $where('member', static fn ($m) => $m->getChildId() === $c)[0] ?? null);

		$provider = $this->createStub(IObligationProvider::class);
		$provider->method('ensure')->willReturnCallback(function (...$a) {
			$this->claims[$a[5]] = $a[3];
			return 500 + $a[5];
		});
		$modules = $this->createStub(ModuleRegistry::class);
		$modules->method('provider')->willReturn($provider);
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(static fn ($k, $d = '') => ['remote_url' => 'https://example.org', 'membership_groups' => 'Partnerverein'][$k] ?? $d);
		$system = $this->createStub(\OCP\IConfig::class);
		$system->method('getSystemValueString')->willReturn('nc-test-secret');
		$audit = $this->createStub(AuditService::class);
		$logger = $this->createStub(\Psr\Log\LoggerInterface::class);
		$access = $this->createStub(PresaleAccessMapper::class);
		$families = new FamilyService($guardians, $children, $regs, $access, $members, $config, $this->createStub(\OCA\Leiterrunde\Service\SettingsService::class),
			$audit, $this->createStub(\OCP\Mail\IMailer::class), $logger, $system, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChangeLog::class));
		$approval = new RegistrationApprovalService($regs, $events, $access, $members, $modules, $audit, $logger, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class));
		$list = $this->createStub(MemberListService::class);
		$list->method('check')->willReturnCallback(static fn ($n, $f) => $n === '123' && $f === 'Mia');
		$sync = $this->createStub(EventSyncService::class);
		$sync->method('websiteHas')->willReturnCallback(fn () => $this->websiteKnows);
		$sync->method('announceRegistrations')->willReturnCallback(function (): void { $this->announced++; });
		$this->service = new ManualRegistrationService($events, $regs, $guardians, $children, $members, $families, $approval, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class),
			new MembershipService($members, $config, $audit, $approval, $children, $guardians), $list, $config, $sync, $audit);
	}

	private static function kid(string $first, array $extra = []): array {
		return $extra + ['first_name' => $first, 'last_name' => 'Test', 'birthdate' => '2016-03-02', 'data' => ['allergien' => 'keine']];
	}

	private static function family(array $kids, array $guardian = [], array $extra = []): array {
		return $extra + ['guardian' => $guardian + ['name' => 'Petra Test', 'email' => 'petra@example.org', 'mobile' => '0170 1234567'], 'children' => $kids];
	}

	private function register(array $in, bool $mayOverride = true): array {
		$p = $this->service->preview($this->event, $in, $mayOverride, self::NOW);
		return $this->service->register($this->event, $in + [
			'request_id' => bin2hex(random_bytes(16)), 'confirmed' => $p['confirm'],
			'expected' => array_map(static fn ($c) => ['status' => $c['status'], 'price' => $c['price']], $p['children']),
		], $mayOverride, self::NOW);
	}

	private function assertRefused(int $status, callable $fn): void {
		$counts = array_map('count', $this->db);
		try {
			$fn();
			$this->fail('should have been refused');
		} catch (ApiException $e) {
			$this->assertSame($status, $e->getStatus());
		}
		$this->assertSame($counts, array_map('count', $this->db), 'nothing stored');
	}

	public function testPreviewShowsTheOutcomeAndStoresNothing(): void {
		$p = $this->service->preview($this->event, self::family([self::kid('Mia'), self::kid('Tom')]), true, self::NOW);
		$this->assertSame([['active', 80.0], ['active', 60.0]], array_map(static fn ($c) => [$c['status'], $c['price']], $p['children']));
		$this->assertSame(['sent', []], [$p['mail'], $p['confirm']]);
		$this->assertSame([0, 0, 0, 0], array_values(array_map('count', $this->db)));
		$this->assertSame([[], 0], [$this->claims, $this->announced]);
	}

	public function testNewFamilyWithSiblings(): void {
		$this->register(self::family([self::kid('Mia'), self::kid('Tom', ['data' => ['schwimmt' => true, 'shirt' => 'M']])]));
		[$mia, $tom] = array_values($this->db['reg']);
		$this->assertSame([1 => '80.00', 2 => '60.00'], $this->claims);
		$this->assertSame('sibling', $tom->getTicketId());
		$this->assertSame($mia->getBookingId(), $tom->getBookingId());
		$this->assertMatchesRegularExpression('/^nc-[a-z0-9]{12}$/', $mia->getRemoteRegId());
		$this->assertSame('EVT3-REG' . $mia->getRemoteRegId(), $mia->getPaymentRef());
		$this->assertSame(['petra@example.org', '0170 1234567'], [$mia->getEmail(), $mia->getPhone()]);
		$this->assertSame(['schwimmt' => '1', 'shirt' => 'M'], json_decode($tom->getData(), true));
		$this->assertCount(1, $this->db['guardian']);
		$this->assertSame(1, $this->announced);
	}

	public function testSecondClickRegistersNobodyAgain(): void {
		$in = self::family([self::kid('Mia')], [], ['request_id' => str_repeat('a', 32), 'expected' => [['status' => 'active', 'price' => 80]]]);
		$this->service->register($this->event, $in, true, self::NOW);
		$this->assertTrue($this->service->register($this->event, $in, true, self::NOW)['repeated']);
		$this->assertCount(1, $this->db['reg']);
	}

	public function testSameChildCannotBeRegisteredTwice(): void {
		$this->register(self::family([self::kid('Mia')]));
		$this->assertRefused(409, fn () => $this->register(['family_id' => 1, 'children' => [['id' => 1]]]));
		$this->assertRefused(409, fn () => $this->register(self::family([self::kid('Mia')], ['email' => 'papa@example.org'])));
		$this->assertRefused(409, fn () => $this->register(self::family([self::kid('Tom'), self::kid('Tom')])));
		$this->db['reg'][1]->setStatus('cancelled');
		$this->assertSame('active', $this->register(['family_id' => 1, 'children' => [['id' => 1]]])['children'][0]['status']);
	}

	public function testLaterChildOfAStoredFamilyGetsTheSiblingPrice(): void {
		$this->register(self::family([self::kid('Mia')]));
		$r = $this->register(['family_id' => 1, 'children' => [self::kid('Tom')]]);
		$this->assertSame([60.0, 'sibling'], [$r['children'][0]['price'], $r['children'][0]['ticket_id']]);
		$this->assertSame(1, $this->db['child'][2]->getGuardianId());
		$this->assertRefused(422, function () {
			$this->db['guardian'][9] = clone $this->db['guardian'][1];
			$this->db['guardian'][9]->setId(9);
			try {
				$this->register(['family_id' => 9, 'children' => [['id' => 1]]]);
			} finally {
				unset($this->db['guardian'][9]);
			}
		});
	}

	public function testPossibleDoubleFamilyHasToBeConfirmed(): void {
		$this->register(self::family([self::kid('Mia')]));
		$in = self::family([self::kid('Tom')], ['email' => 'PETRA@example.org']);
		$p = $this->service->preview($this->event, $in, true, self::NOW);
		$this->assertSame([['family'], [1]], [$p['confirm'], array_column($p['possible_families'], 'id')]);
		$expected = [['status' => $p['children'][0]['status'], 'price' => $p['children'][0]['price']]];
		$this->assertRefused(409, fn () => $this->service->register($this->event, $in + ['request_id' => str_repeat('b', 32), 'expected' => $expected], true, self::NOW));
		$this->register($in);
		$this->assertCount(2, $this->db['guardian']);
	}

	public function testFullEvent(): void {
		$this->event->setCapacity(1);
		$both = self::family([self::kid('Mia'), self::kid('Tom')]);
		$this->assertSame(['active', 'waitlisted'], array_column($this->service->preview($this->event, $both, true, self::NOW)['children'], 'status'));
		$this->assertRefused(403, fn () => $this->register($both + ['overbook' => true], false));
		$this->register($both + ['overbook' => true]);
		$this->assertSame(['active', 'active'], array_map(static fn ($r) => $r->getStatus(), array_values($this->db['reg'])));
		$this->register(self::family([self::kid('Lea')], ['email' => 'andere@example.org']), false);
		$this->assertSame('waitlisted', $this->db['reg'][3]->getStatus());
		$this->assertArrayNotHasKey(3, $this->claims, 'nothing to pay on the waiting list');
	}

	public function testChangedOutcomeHasToBeSeenFirst(): void {
		$this->event->setCapacity(1);
		$in = self::family([self::kid('Mia')], [], ['request_id' => str_repeat('c', 32), 'expected' => [['status' => 'active', 'price' => 80]]]);
		$this->register(self::family([self::kid('Lea')], ['email' => 'andere@example.org']));
		$this->assertRefused(409, fn () => $this->service->register($this->event, $in, true, self::NOW));
	}

	public function testManualConfirmation(): void {
		$this->event->setConfirmation(Event::CONFIRM_MANUAL);
		$in = self::family([self::kid('Mia')]);
		$this->assertSame('pending', $this->service->preview($this->event, $in, false, self::NOW)['children'][0]['status']);
		$this->assertRefused(403, fn () => $this->register($in + ['confirm_pending' => true], false));
		$this->register($in + ['confirm_pending' => true]);
		$this->assertSame('active', $this->db['reg'][1]->getStatus());
	}

	public function testClosedRegistration(): void {
		$this->event->setRegStartAt(self::NOW + 3600);
		$in = self::family([self::kid('Mia')]);
		$this->assertRefused(403, fn () => $this->register($in, false));
		$p = $this->service->preview($this->event, $in, true, self::NOW);
		$this->assertSame(['not_started', ['closed']], [$p['closed'], $p['confirm']]);
		$this->event->setRegStartAt(null);
		$this->event->setRegPausedAt(self::NOW - 10);
		$this->assertSame('paused', $this->service->preview($this->event, $in, true, self::NOW)['closed']);
		$this->event->setRegOffAt(self::NOW - 10);
		$this->assertSame('off', $this->service->preview($this->event, $in, true, self::NOW)['closed']);
		$this->event->setRegOffAt(null);
		$this->event->setWebVisibility(Event::WEB_OFF);
		$this->assertSame('off', $this->service->preview($this->event, $in, true, self::NOW)['closed']);
		$this->event->setWebVisibility(Event::WEB_LIST);
		$this->event->setRegDeadline('2026-12-24');
		$this->assertSame('deadline', $this->service->preview($this->event, $in, true, self::NOW)['closed']);
		$this->register($in);
		$this->assertCount(1, $this->db['reg']);
	}

	public function testMembership(): void {
		$member = fn (string $first, array $extra) => $this->register(self::family([self::kid($first, $extra)], ['email' => $first . '@example.org']))['children'][0];
		$this->assertRefused(422, fn () => $member('Tom', ['member_number' => '123']));
		$this->assertRefused(422, fn () => $member('Tom', ['ticket' => 'member']));
		$this->assertRefused(422, fn () => $member('Tom', ['membership_group' => 'Unbekannt']));
		$this->assertSame(['active', 45.0], array_values(array_intersect_key($member('Mia', ['member_number' => '123']), ['status' => 1, 'price' => 1])));
		$partner = $member('Tom', ['member_number' => '9', 'membership_group' => 'Partnerverein']);
		$this->assertSame(['pending', true, 45.0], [$partner['status'], $partner['awaiting_membership'], $partner['price']]);
		$this->assertSame(MembershipVerification::STATUS_PENDING, $this->db['member'][2]->getStatus());
		// The price depends on the decision, so nobody can be confirmed before it.
		$late = $this->register(self::family([self::kid('Ben', ['membership_group' => 'Partnerverein'])], ['email' => 'ben@example.org']) + ['confirm_pending' => true]);
		$this->assertSame('pending', $late['children'][0]['status']);
	}

	public function testChosenTicketWins(): void {
		$r = $this->register(self::family([self::kid('Mia', ['ticket' => 'sibling'])]));
		$this->assertSame(60.0, $r['children'][0]['price']);
		$this->assertRefused(422, fn () => $this->register(self::family([self::kid('Tom', ['ticket' => 'tffffffff'])], ['email' => 'x@example.org'])));
	}

	/** Without an ID the website never hears of the registration. */
	public function testWithoutEmails(): void {
		$cases = [
			'no_email' => [['email' => ''], []],
			'sent' => [['email' => 'a@example.org'], ['notify' => false]],
		];
		foreach ($cases as $mail => [$guardian, $extra]) {
			$r = $this->register(self::family([self::kid('Kind' . $mail)], $guardian, $extra));
			$reg = $this->db['reg'][$r['children'][0]['id']];
			$this->assertSame([$mail, null], [$r['mail'], $reg->getRemoteRegId()]);
			$this->assertMatchesRegularExpression('/^EVT3-REGnc-[a-z0-9]{12}$/', $reg->getPaymentRef());
		}
		$this->websiteKnows = false;
		$this->assertSame('old_website', $this->register(self::family([self::kid('Lea')], ['email' => 'b@example.org']))['mail']);
		$this->assertNull($this->db['reg'][3]->getRemoteRegId());
		$this->websiteKnows = null;
		$this->event->setRemoteId(null);
		$this->assertSame('unpublished', $this->register(self::family([self::kid('Ida')], ['email' => 'c@example.org']))['mail']);
		$this->assertNotNull($this->db['reg'][4]->getRemoteRegId());
	}

	public function testStorageFollowsTheConsent(): void {
		$this->register(self::family([self::kid('Mia')]));
		$end = strtotime('2027-07-10') + 90 * 86400;
		$this->assertSame([false, $end], [$this->db['guardian'][1]->getConsent(), $this->db['child'][1]->getPurgeAfter()]);
		// A later event keeps the data longer, an earlier one does not shorten it.
		$this->db['reg'] = [];
		$this->event->setStartDate('2027-10-01');
		$this->event->setEndDate('2027-10-05');
		$this->register(['family_id' => 1, 'children' => [['id' => 1]]]);
		$this->assertSame($later = strtotime('2027-10-05') + 90 * 86400, $this->db['child'][1]->getPurgeAfter());
		$this->db['reg'] = [];
		$this->event->setStartDate('2027-02-01');
		$this->event->setEndDate('2027-02-02');
		$this->register(['family_id' => 1, 'children' => [['id' => 1]]]);
		$this->assertSame($later, $this->db['child'][1]->getPurgeAfter());
		$this->register(self::family([self::kid('Tom')], ['email' => 'ja@example.org'], ['consent' => true]));
		$this->assertTrue($this->db['guardian'][2]->getConsent());
	}

	public function testInvalidInput(): void {
		foreach ([
			self::family([]), self::family([self::kid('')]), self::family([self::kid('Mia', ['birthdate' => '2016-02-31'])]),
			self::family([self::kid('Mia')], ['name' => ' ']), self::family([self::kid('Mia')], ['email' => 'keine']),
			self::family([self::kid('Mia', ['data' => ['shirt' => 'XXL']])]), self::family(['Mia']),
		] as $in) {
			$this->assertRefused(422, fn () => $this->register($in));
		}
		$p = $this->service->preview($this->event, self::family([self::kid('Mia', ['data' => []])]), true, self::NOW);
		$this->assertSame(['Allergien'], $p['children'][0]['missing']);
	}
}
