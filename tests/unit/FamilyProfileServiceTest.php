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
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyProfileService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCP\IConfig;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FamilyProfileServiceTest extends TestCase {
	private const NOW = 1798100000;

	/** @var Guardian[] */
	private array $guardians = [];
	/** @var Child[] */
	private array $children = [];
	/** @var Registration[] */
	private array $regs = [];
	/** @var array<int, Event> */
	private array $events = [];
	private array $mails = [];
	private array $audit = [];
	/** @var int[] payment claims dropped */
	private array $dropped = [];
	private bool $mailFails = false;
	private FamilyProfileService $svc;

	protected function setUp(): void {
		$this->guardians = [$this->guardian(2, 'Max@Example.org'), $this->guardian(5, 'other@example.org')];
		$this->children = [$this->child(7, 2, 'Emma'), $this->child(8, 5, 'Fremd')];
		$this->events = [
			1 => $this->event(1, 'Zeltlager', 20),
			2 => $this->event(2, 'Letztes Jahr', -30),
			3 => $this->event(3, 'Uralt', -900),
		];
		$this->regs = [$this->reg(1, 1, 7, 2), $this->reg(2, 2, 7, 2), $this->reg(3, 3, 7, 2), $this->reg(4, 1, 8, 5)];

		$gm = $this->createStub(GuardianMapper::class);
		$gm->method('findAllByEmail')->willReturnCallback(fn (string $m) => array_values(array_filter(
			$this->guardians, static fn ($g) => mb_strtolower((string)$g->getEmail()) === $m)));
		$gm->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_filter(
			$this->guardians, static fn ($g) => in_array($g->getId(), $ids, true))));
		$cm = $this->createStub(ChildMapper::class);
		$cm->method('findForGuardian')->willReturnCallback(fn (int $id) => array_values(array_filter(
			$this->children, static fn ($c) => $c->getGuardianId() === $id)));
		$rm = $this->createStub(RegistrationMapper::class);
		$rm->method('findForGuardian')->willReturnCallback(fn (int $id) => array_values(array_filter(
			$this->regs, static fn ($r) => $r->getGuardianId() === $id)));
		$em = $this->createStub(EventMapper::class);
		$em->method('find')->willReturnCallback(fn (int $id) => $this->events[$id] ?? throw new \RuntimeException('gone'));
		$settings = $this->createStub(SettingsService::class);
		$settings->method('get')->willReturn('shared-with-website');
		$rm->method('update')->willReturnArgument(0);
		$claims = $this->createStub(IObligationProvider::class);
		$claims->method('cancelIfUnpaid')->willReturnCallback(function (int $id): void { $this->dropped[] = $id; });
		$modules = $this->createStub(ModuleRegistry::class);
		$modules->method('provider')->willReturn($claims);
		$approval = new RegistrationApprovalService($rm, $em, $this->createStub(PresaleAccessMapper::class),
			$this->createStub(MembershipVerificationMapper::class), $modules, $this->createStub(AuditService::class), $this->createStub(LoggerInterface::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class));
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('nextcloud-only');
		$audit = $this->createStub(AuditService::class);
		$audit->method('diff')->willReturnCallback(function (...$a): void { $this->audit[] = $a; });
		$mailer = $this->createStub(IMailer::class);
		$mailer->method('createMessage')->willReturnCallback(function () {
			$m = $this->createStub(IMessage::class);
			$m->method('setTo')->willReturnCallback(function (array $to) use ($m) { $this->mails[] = ['to' => $to]; return $m; });
			$m->method('setPlainBody')->willReturnCallback(function (string $b) use ($m) { $this->mails[count($this->mails) - 1]['body'] = $b; return $m; });
			return $m;
		});
		$mailer->method('send')->willReturnCallback(fn () => $this->mailFails ? throw new \RuntimeException('smtp down') : []);
		$logger = $this->createStub(LoggerInterface::class);
		$sysConfig = $this->createStub(\OCP\IConfig::class);
		$sysConfig->method('getSystemValueString')->willReturn('nc-test-secret');
		$families = new FamilyService($gm, $cm, $rm, $this->createStub(PresaleAccessMapper::class), $this->createStub(MembershipVerificationMapper::class),
			$this->createStub(ModuleConfigService::class), $settings, $audit, $mailer, $logger, $sysConfig, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChangeLog::class));
		$folders = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventFolderService::class);
		$folders->method('linkUrl')->willReturnCallback(static fn ($e, string $kind) => 'https://cloud.example/s/' . $kind);
		$this->svc = new FamilyProfileService($families, $gm, $cm, $rm, $em, $approval, $config, $audit, $mailer, $logger, $folders);
	}

	private function guardian(int $id, string $email): Guardian {
		$g = new Guardian();
		$g->setId($id);
		$g->setName('Max Mustermann');
		$g->setEmail($email);
		$g->setMobile('0170 1234567');
		$g->setStreet('Musterstr.');
		$g->setHouseNumber('12');
		$g->setZip('12345');
		$g->setCity('Musterstadt');
		$g->applyEmergencyContacts([['name' => 'Max Mustermann', 'phone' => '0170 1234567'], ['name' => 'Oma Inge', 'phone' => '02361 99988']]);
		return $g;
	}

	private function child(int $id, int $guardianId, string $first): Child {
		$c = new Child();
		$c->setId($id);
		$c->setGuardianId($guardianId);
		$c->setFirstName($first);
		$c->setLastName('Mustermann');
		$c->setBirthdate('2014-03-02');
		return $c;
	}

	private function event(int $id, string $title, int $days): Event {
		$e = new Event();
		$e->setId($id);
		$e->setTitle($title);
		$e->setStartDate(date('Y-m-d', self::NOW + $days * 86400));
		$e->setFee('25.00');
		return $e;
	}

	private function reg(int $id, int $eventId, int $childId, int $guardianId): Registration {
		$r = new Registration();
		$r->setId($id);
		$r->setEventId($eventId);
		$r->setChildId($childId);
		$r->setGuardianId($guardianId);
		$r->setPhone('0170 1234567');
		$r->setPaymentRef('EVT' . $eventId . '-REG' . $id);
		$r->setData('{"allergien":"Nuss"}');
		return $r;
	}

	private function code(): string {
		preg_match('/\n([A-Z0-9]{8})\n/', end($this->mails)['body'], $m);
		return $m[1];
	}

	private function session(string $email = 'max@example.org'): string {
		$c = $this->svc->requestCode($email, self::NOW);
		return $this->svc->open($email, $c['challenge_token'], $this->code(), self::NOW)['session_token'];
	}

	private function fails(int $status, callable $fn): void {
		try {
			$fn();
		} catch (ApiException $e) {
			$this->assertSame($status, $e->getStatus());
			return;
		}
		$this->fail('expected ApiException ' . $status);
	}

	public function testAnswerDoesNotRevealWhetherTheAddressIsKnown(): void {
		$known = $this->svc->requestCode('max@example.org', self::NOW);
		$this->assertCount(1, $this->mails);
		$this->assertSame(['Max@Example.org' => 'Max Mustermann'], $this->mails[0]['to'], 'the stored address, not the typed one');
		$this->assertStringEndsWith("\n--\n" . \OCA\LeiterrundeVeranstaltungen\Service\MailText::FOOTER . "\n", $this->mails[0]['body']);
		$unknown = $this->svc->requestCode('nobody@example.org', self::NOW);
		$this->assertCount(1, $this->mails);
		$this->mailFails = true;
		$failed = $this->svc->requestCode('max@example.org', self::NOW);
		foreach ([$unknown, $failed] as $other) {
			$this->assertSame(array_keys($known), array_keys($other));
			$this->assertSame(strlen($known['challenge_token']), strlen($other['challenge_token']));
			$this->assertSame($known['expires_at'], $other['expires_at']);
		}
	}

	public function testCodeOpensOnlyItsOwnAddressAndExpires(): void {
		$c = $this->svc->requestCode('max@example.org', self::NOW);
		$code = $this->code();
		$t = $c['challenge_token'];
		$this->fails(403, fn () => $this->svc->open('max@example.org', $t, 'AAAAAAAA', self::NOW));
		$this->fails(403, fn () => $this->svc->open('other@example.org', $t, $code, self::NOW));
		$this->fails(403, fn () => $this->svc->open('max@example.org', $t, $code, self::NOW + FamilyProfileService::CODE_TTL + 1));
		$this->fails(403, fn () => $this->svc->open('max@example.org', ($c['expires_at'] + 1) . strstr($t, '.'), $code, self::NOW));
		$this->assertNotSame('', $this->svc->open(' MAX@example.org', $t, strtolower(substr($code, 0, 4) . '-' . substr($code, 4)), self::NOW)['session_token']);
	}

	/** The website knows the shared secret. That must not be enough to open a family. */
	public function testSharedSecretCannotForgeASession(): void {
		$session = $this->session();
		$body = substr($session, 0, (int)strrpos($session, '.'));
		foreach (['shared-with-website', ''] as $secret) {
			$forged = $body . '.' . hash_hmac('sha256', 'lrprofile.v1.session|' . $body, $secret);
			$this->fails(403, fn () => $this->svc->show($forged, self::NOW));
		}
		$c = $this->svc->requestCode('max@example.org', self::NOW);
		$this->fails(403, fn () => $this->svc->show($c['challenge_token'], self::NOW));
	}

	public function testShowsOnlyTheOwnFamilyWithoutSensitiveDetails(): void {
		$families = $this->svc->show($this->session(), self::NOW)['families'];
		$this->assertCount(1, $families);
		$json = (string)json_encode($families);
		foreach (['Fremd', 'Nuss', '99988', '"guardian_id"', 'Uralt'] as $hidden) {
			$this->assertStringNotContainsString($hidden, $json);
		}
		$this->assertSame(['Letztes Jahr', 'Zeltlager'], array_column($families[0]['children'][0]['registrations'], 'title'));
		$this->assertSame('**88', $families[0]['emergency_contacts'][1]['masked_phone']);
		$this->assertSame('EVT1-REG1', $families[0]['children'][0]['registrations'][1]['payment_ref']);
		$this->assertSame('https://cloud.example/s/upload', $families[0]['children'][0]['registrations'][1]['photo_upload']);
		$this->assertSame('https://cloud.example/s/view', $families[0]['children'][0]['registrations'][1]['photo_view']);
	}

	public function testNoPaymentReferenceBeforeConfirmation(): void {
		$this->regs[0]->setStatus('waitlisted');
		$r = $this->svc->show($this->session(), self::NOW)['families'][0]['children'][0]['registrations'][1];
		$this->assertSame(['pending', true, null, null, null], [$r['status'], $r['waitlisted'], $r['payment_ref'], $r['payment_state'], $r['photo_upload']]);
	}

	public function testSessionEndsWithTimeAndWithTheAddress(): void {
		$s = $this->session();
		$this->fails(403, fn () => $this->svc->show($s, self::NOW + FamilyProfileService::SESSION_TTL + 1));
		$this->guardians[0]->setEmail('new@example.org');
		$this->fails(403, fn () => $this->svc->show($s, self::NOW));
	}

	private function change(string $s, array $change, ?string $family = null): array {
		$f = $this->svc->show($s, self::NOW)['families'][0];
		return $this->svc->update($s, ['family' => $family ?? $f['ref'], 'version' => $f['version']] + $change, self::NOW)['families'][0];
	}

	public function testLockedFieldsStayLocked(): void {
		$s = $this->session();
		$address = ['street' => 'Neuweg', 'house_number' => '3a', 'zip' => '45657', 'city' => 'Recklinghausen'];
		$f = $this->change($s, ['address' => $address + ['name' => 'X', 'email' => 'x@example.org', 'consent' => true],
			'name' => 'X', 'children' => [['first_name' => 'X']]]);
		$this->assertSame('Neuweg', $f['street']);
		$this->assertSame(['Max Mustermann', 'Max@Example.org', 'Emma'], [$f['name'], $f['email'], $f['children'][0]['first_name']]);
		$this->assertFalse($this->guardians[0]->getConsent());
		$this->assertContains('guardian', array_column($this->audit, 0));
	}

	public function testForeignFamilyAndStaleVersionAreRefused(): void {
		$s = $this->session();
		$other = $this->svc->show($this->session('other@example.org'), self::NOW)['families'][0];
		$address = ['address' => ['street' => 'Neuweg', 'house_number' => '3', 'zip' => '45657', 'city' => 'X']];
		$this->fails(404, fn () => $this->svc->update($s, ['family' => $other['ref'], 'version' => $other['version']] + $address, self::NOW));
		$mine = $this->svc->show($s, self::NOW)['families'][0];
		$this->guardians[0]->setCity('Vom Team geändert');
		$this->fails(409, fn () => $this->svc->update($s, ['family' => $mine['ref'], 'version' => $mine['version']] + $address, self::NOW));
		$this->assertSame('Vom Team geändert', $this->guardians[0]->getCity());
	}

	public function testNewNumberReplacesItsCopies(): void {
		$f = $this->change($this->session(), ['contact' => ['mobile' => '0151 5550000', 'phone' => '']]);
		$this->assertSame('0151 5550000', $f['mobile']);
		$this->assertSame(['0151 5550000', '02361 99988'], array_column($this->guardians[0]->emergencyContacts(), 'phone'));
		$this->assertSame(['0151 5550000', '0170 1234567', '0170 1234567', '0170 1234567'], array_map(static fn ($r) => $r->getPhone(), $this->regs));
	}

	public function testEmergencyContacts(): void {
		$s = $this->session();
		$f = $this->change($s, ['add_emergency_contact' => ['name' => 'Opa', 'phone' => '02361 111222']]);
		$this->assertCount(3, $f['emergency_contacts']);
		foreach ([1, 1] as $i) {
			$f = $this->change($s, ['remove_emergency_contact' => $f['emergency_contacts'][$i]['ref']]);
		}
		$this->assertSame(['Max Mustermann'], array_column($f['emergency_contacts'], 'name'));
		$this->fails(422, fn () => $this->change($s, ['remove_emergency_contact' => $f['emergency_contacts'][0]['ref']]));
	}

	/** Registered on 24 December, German time: possible until the end of 7 January. */
	public function testFamilyCancelsWithinFourteenDays(): void {
		$at = static fn (string $t) => (new \DateTimeImmutable($t, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$this->events[1]->setStartDate('2027-02-01');
		foreach ([['2027-01-07 23:59', true], ['2027-01-08 00:01', false]] as [$time, $possible]) {
			$this->regs[0]->setCreatedAt($at('2026-12-24 00:30'));
			$this->regs[0]->setStatus('active');
			$this->regs[0]->setObligationId(77);
			$c = $this->svc->requestCode('max@example.org', $at($time));
			$session = $this->svc->open('max@example.org', $c['challenge_token'], $this->code(), $at($time))['session_token'];
			$f = $this->svc->show($session, $at($time))['families'][0];
			$r = array_column($f['children'][0]['registrations'], null, 'title')['Zeltlager'];
			$this->assertSame([$possible, '2027-01-07'], [$r['can_cancel'], $r['cancel_until']]);
			$cancel = fn () => $this->svc->update($session, ['family' => $f['ref'], 'version' => $f['version'], 'cancel_registration' => $r['ref']], $at($time));
			if ($possible) {
				$cancel();
				$cancel();
				$this->assertSame('cancelled', $this->regs[0]->getStatus());
				$this->assertSame([77], $this->dropped, 'sent twice, cancelled once');
				$this->assertSame('cancelled_by_family', end($this->audit)[3]['_action']);
			} else {
				$this->fails(422, $cancel);
				$this->assertSame('active', $this->regs[0]->getStatus());
			}
		}
	}

	public function testCannotCancelForeignOrStartedRegistrations(): void {
		$session = $this->session();
		$f = $this->svc->show($session, self::NOW)['families'][0];
		$foreign = $this->svc->show($this->session('other@example.org'), self::NOW)['families'][0]['children'][0]['registrations'][0]['ref'];
		$change = ['family' => $f['ref'], 'version' => $f['version']];
		$this->fails(404, fn () => $this->svc->update($session, $change + ['cancel_registration' => $foreign], self::NOW));
		$this->regs[0]->setCreatedAt(self::NOW - 86400);
		$this->events[1]->setStartDate(date('Y-m-d', self::NOW));
		$own = array_column($this->svc->show($session, self::NOW)['families'][0]['children'][0]['registrations'], null, 'title')['Zeltlager']['ref'];
		$this->fails(422, fn () => $this->svc->update($session, $change + ['cancel_registration' => $own], self::NOW));
		$this->assertSame(['active', 'active'], [$this->regs[0]->getStatus(), $this->regs[3]->getStatus()]);
	}

	public function testInvalidInput(): void {
		$s = $this->session();
		foreach ([
			['contact' => ['mobile' => '']], ['contact' => ['mobile' => 'abc']], ['contact' => ['mobile' => ['x']]],
			['address' => ['street' => 'Weg', 'house_number' => '', 'zip' => '1', 'city' => 'X']],
			['add_emergency_contact' => ['name' => "\n", 'phone' => '02361 111222']],
			['add_emergency_contact' => ['name' => str_repeat('x', 256), 'phone' => '02361 111222']],
		] as $bad) {
			$this->fails(422, fn () => $this->change($s, $bad));
		}
		$this->fails(400, fn () => $this->change($s, []));
		$this->fails(422, fn () => $this->svc->requestCode("a@example.org\r\nBcc: b@example.org", self::NOW));
	}
}
