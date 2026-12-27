<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use PHPUnit\Framework\TestCase;

class FamilyServiceTest extends TestCase {
	private function service(array $deps = []): FamilyService {
		if (!isset($deps['settings'])) {
			$deps['settings'] = $this->createMock(\OCA\Leiterrunde\Service\SettingsService::class);
			$deps['settings']->method('get')->willReturn('test-secret');
		}
		if (!isset($deps['moduleConfig'])) {
			$deps['moduleConfig'] = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService::class);
			$deps['moduleConfig']->method('get')->willReturnCallback(static fn ($k, $d = '') => $d);
		}
		if (!isset($deps['mailer'])) {
			$message = $this->createMock(\OCP\Mail\IMessage::class);
			$deps['mailer'] = $this->createMock(\OCP\Mail\IMailer::class);
			$deps['mailer']->method('createMessage')->willReturn($message);
		}
		$deps += [
			'guardianMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class),
			'childMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class),
			'regMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class),
			'presaleAccessMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class),
			'membershipMapper' => $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper::class),
			'audit' => $this->createMock(\OCA\Leiterrunde\Service\AuditService::class),
			'logger' => $this->createMock(\Psr\Log\LoggerInterface::class),
		];
		$sysConfig = $this->createStub(\OCP\IConfig::class);
		$sysConfig->method('getSystemValueString')->willReturn('nc-test-secret');
		return new FamilyService(
			$deps['guardianMapper'], $deps['childMapper'], $deps['regMapper'], $deps['presaleAccessMapper'], $deps['membershipMapper'],
			$deps['moduleConfig'], $deps['settings'], $deps['audit'], $deps['mailer'], $deps['logger'],
			$sysConfig,
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChangeLog::class),
		);
	}

	private function guardian(int $id, bool $consent = true): Guardian {
		$g = new Guardian();
		$g->setId($id);
		$g->setName('Max Mustermann');
		$g->setEmail('max@example.org');
		$g->setMobile('0170 1234567');
		$g->setConsent($consent);
		$g->setLastUsedAt(1700000000);
		return $g;
	}

	private function child(int $id, int $guardianId, string $state = Child::LINK_CONFIRMED): Child {
		$c = new Child();
		$c->setId($id);
		$c->setGuardianId($guardianId);
		$c->setFirstName('Emma');
		$c->setLastName('Mustermann');
		$c->setBirthdate('2014-03-02');
		$c->setNameNorm(FamilyService::normalizeName('Emma', 'Mustermann'));
		$c->setLinkState($state);
		return $c;
	}

	public function testNormalizeName(): void {
		$this->assertSame('emmamustermann', FamilyService::normalizeName('Emma', 'Mustermann'));
		$this->assertSame('emmamueller', FamilyService::normalizeName(' Emma ', 'Müller'));
		$this->assertSame('annamariaweiss', FamilyService::normalizeName('Anna-Maria', 'Weiß'));
		$this->assertSame('juniorobrien', FamilyService::normalizeName('Júnior', 'Ó Brien'));
	}

	public function testNewFamilyIsNamedAfterChildSurname(): void {
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('insert')->willReturnCallback(static function ($g) { $g->setId(9); return $g; });
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('insert')->willReturnCallback(static function ($c) { $c->setId(7); return $c; });
		$r = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm])->resolveFamily([
			'child' => ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02'],
			'guardian' => ['name' => 'Erika Beispiel'],
		], '2027-08-01', time());
		$this->assertSame('Familie Mustermann', $r['guardian']->getFamilyName());
		$this->assertSame('Erika Beispiel', $r['guardian']->getName());
	}

	public function testWebsiteSendsSeveralEmergencyContacts(): void {
		$child = $this->child(7, 2);
		$guardian = $this->guardian(2);
		$guardian->setEmergencyName('Oma');
		$guardian->setEmergencyPhone('02361 999');
		$cm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($child);
		$gm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($guardian);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$send = fn (array $g) => $svc->resolveFamily(['lookup_token' => $svc->issueLookupToken(7, 2), 'guardian' => $g], null, time());

		$send(['emergency_name' => '', 'emergency_phone' => '', 'emergency_contacts' => []]);
		$this->assertSame([['name' => 'Oma', 'phone' => '02361 999']], $guardian->emergencyContacts());

		$new = [['name' => 'Max Mustermann', 'phone' => '0170 1'], ['name' => 'Tante', 'phone' => '0170 2']];
		$send(['emergency_name' => 'Max Mustermann', 'emergency_phone' => '0170 1', 'emergency_contacts' => $new]);
		$this->assertSame([...$new, ['name' => 'Oma', 'phone' => '02361 999']], $guardian->emergencyContacts());

		$this->expectException(ApiException::class);
		$send(['emergency_contacts' => ['Oma']]);
	}

	public function testKnownFamilyKeepsAndRemovesContactsWithoutSeeingNumbers(): void {
		$oma = ['name' => 'Oma', 'phone' => '02361 999'];
		$opa = ['name' => 'Opa', 'phone' => '0170 1234567'];
		$new = ['name' => 'Tante', 'phone' => '0170 2'];
		$guardian = $this->guardian(2);
		$guardian->applyEmergencyContacts([$oma, $opa]);
		$cm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($this->child(7, 2));
		$gm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($guardian);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$send = fn (array $g) => $svc->resolveFamily(['lookup_token' => $svc->issueLookupToken(7, 2), 'guardian' => $g], null, time());

		$hints = $svc->emergencyContactHints(2);
		$this->assertSame([['Oma', '**99'], ['Opa', '**67']], array_map(static fn ($c) => [$c['name'], $c['masked_phone']], $hints));
		$this->assertStringNotContainsString('1234567', json_encode($hints));
		[$refOma, $refOpa] = array_column($hints, 'ref');

		$send(['emergency_contacts' => [['ref' => $refOma], ['ref' => $refOpa]]]);
		$this->assertSame([$oma, $opa], $guardian->emergencyContacts());

		$send(['emergency_contacts' => [], 'emergency_contacts_removed' => [$refOma, $refOpa]]);
		$this->assertSame([$oma, $opa], $guardian->emergencyContacts(), 'nie ganz ohne Notfallkontakt');

		$send(['emergency_contacts' => [['ref' => $refOpa], $new, ['ref' => 'unbekannt'], ['ref' => ['x']]], 'emergency_contacts_removed' => [$refOma, ['x']]]);
		$this->assertSame([$opa, $new], $guardian->emergencyContacts());

		// Doppelt übertragen ändert nichts mehr.
		$send(['emergency_contacts' => [['ref' => $refOpa], $new], 'emergency_contacts_removed' => [$refOma]]);
		$this->assertSame([$opa, $new], $guardian->emergencyContacts());
	}

	public function testEmergencyContactsRoundtrip(): void {
		$g = $this->guardian(2);
		$g->setEmergencyName('Marta');
		$g->setEmergencyPhone('1');
		$this->assertSame([['name' => 'Marta', 'phone' => '1']], $g->jsonSerialize()['emergency_contacts']);
		$list = [['name' => 'Marta', 'phone' => '1'], ['name' => 'Opa Jörg', 'phone' => '2'], ['name' => '', 'phone' => '3']];
		$g->applyEmergencyContacts(FamilyService::normalizeEmergencyContacts([...$list, ['name' => ' ', 'phone' => '']]));
		$this->assertSame($list, $g->emergencyContacts());
		$this->assertSame('Marta', $g->getEmergencyName());
		$this->assertArrayNotHasKey('emergency_extra', $g->jsonSerialize());
		$g->applyEmergencyContacts([]);
		$this->assertSame([], $g->emergencyContacts());
		$this->assertNull($g->getEmergencyName());
	}

	public function testEmergencyContactsRejectInvalidInput(): void {
		foreach ([['x'], [['name' => str_repeat('a', 256)]], array_fill(0, 11, ['name' => 'a'])] as $bad) {
			try {
				FamilyService::normalizeEmergencyContacts($bad);
				$this->fail('expected ApiException');
			} catch (ApiException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testMaskEmail(): void {
		$this->assertSame('m***@e***.org', FamilyService::maskEmail('max@example.org'));
		$this->assertNull(FamilyService::maskEmail(null));
		$this->assertNull(FamilyService::maskEmail('kein-email'));
	}

	public function testMaskPhone(): void {
		$this->assertSame('**** *****67', FamilyService::maskPhone('0170 1234567'));
		$this->assertSame('+** *** ****56', FamilyService::maskPhone('+49 170 999956'));
		$this->assertNull(FamilyService::maskPhone(null));
	}

	public function testLookupTokenRoundtrip(): void {
		$svc = $this->service();
		$token = $svc->issueLookupToken(5, 2, 1700000000);
		$this->assertSame(['child_id' => 5, 'guardian_id' => 2], $svc->verifyLookupToken($token, 1700000001));
	}

	public function testLookupTokenTampered(): void {
		$svc = $this->service();
		$token = $svc->issueLookupToken(5, 2, 1700000000);
		$this->assertNull($svc->verifyLookupToken($token . 'x', 1700000001));
		$this->assertNull($svc->verifyLookupToken(str_replace('.5.', '.6.', $token), 1700000001));
	}

	public function testLookupTokenExpired(): void {
		$svc = $this->service();
		$token = $svc->issueLookupToken(5, 2, 1700000000);
		$this->assertNull($svc->verifyLookupToken($token, 1700000000 + FamilyService::LOOKUP_TOKEN_TTL + 10));
	}

	public function testLookupChallengeRoundtrip(): void {
		$svc = $this->service();
		$token = $svc->issueLookupChallenge(5, 2, 'ABCD2345', 1700000000);
		$this->assertSame(['child_id' => 5, 'guardian_id' => 2], $svc->verifyLookupChallenge($token, 'abcd-2345', 1700000001));
	}

	public function testLookupChallengeRejectsWrongCodeAndTampering(): void {
		$svc = $this->service();
		$token = $svc->issueLookupChallenge(5, 2, 'ABCD2345', 1700000000);
		$this->assertNull($svc->verifyLookupChallenge($token, 'WXYZ2345', 1700000001));
		$this->assertNull($svc->verifyLookupChallenge($token . 'x', 'ABCD2345', 1700000001));
		$this->assertNull($svc->verifyLookupChallenge($token, 'ABCD2345', 1700000000 + FamilyService::LOOKUP_CHALLENGE_TTL + 10));
	}

	public function testLookupCodeAlphabetAndLength(): void {
		$code = $this->service()->newLookupCode();
		$this->assertSame(8, strlen($code));
		$this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]+$/', $code);
	}

	public function testLookupFound(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2));
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$r = $svc->lookup('Emma', 'Mustermann', '2014-03-02');
		$this->assertTrue($r['found']);
		$this->assertSame('m***@e***.org', $r['masked_email']);
		$this->assertNotNull($r['challenge_token']);
		$this->assertArrayNotHasKey('lookup_token', $r);
	}


	public function testLookupEmailsChallengeToStoredGuardianAddress(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2));
		$message = $this->createMock(\OCP\Mail\IMessage::class);
		$message->expects($this->once())->method('setTo')->with(['max@example.org' => 'Max Mustermann']);
		$message->expects($this->once())->method('setPlainBody')->with($this->logicalAnd(
			$this->stringContains('Code:'),
			$this->stringContains('Emma'),
			$this->logicalNot($this->stringContains('max@example.org')),
		));
		$mailer = $this->createMock(\OCP\Mail\IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects($this->once())->method('send')->with($message);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'mailer' => $mailer]);
		$r = $svc->lookup('Emma', 'Mustermann', '2014-03-02');
		$this->assertTrue($r['found']);
		$this->assertStringNotContainsString('max@example.org', (string)$r['challenge_token']);
	}

	public function testLookupMailFailureDoesNotReturnChallenge(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2));
		$message = $this->createMock(\OCP\Mail\IMessage::class);
		$mailer = $this->createMock(\OCP\Mail\IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'mailer' => $mailer]);
		$this->expectException(ApiException::class);
		$this->expectExceptionMessage('verification email could not be sent');
		$svc->lookup('Emma', 'Mustermann', '2014-03-02');
	}

	public function testLookupRejectedRecipientDoesNotReturnChallenge(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2));
		$message = $this->createMock(\OCP\Mail\IMessage::class);
		$mailer = $this->createMock(\OCP\Mail\IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('send')->willReturn(['max@example.org']);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'mailer' => $mailer]);
		$this->expectException(ApiException::class);
		$this->expectExceptionMessage('verification email could not be sent');
		$svc->lookup('Emma', 'Mustermann', '2014-03-02');
	}

	public function testLookupSkipsWithoutConsent(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2, false));
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$this->assertSame(['found' => false], $svc->lookup('Emma', 'Mustermann', '2014-03-02'));
	}

	public function testLookupSkipsPendingLink(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2, Child::LINK_PENDING)]);
		$svc = $this->service(['childMapper' => $cm]);
		$this->assertSame(['found' => false], $svc->lookup('Emma', 'Mustermann', '2014-03-02'));
	}

	public function testLookupAmbiguous(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2), $this->child(6, 3)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturnCallback(fn ($id) => $this->guardian($id));
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$this->assertSame(['found' => 'ambiguous'], $svc->lookup('Emma', 'Mustermann', '2014-03-02'));
	}

	public function testLookupSameGuardianNotAmbiguous(): void {
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findByLookup')->willReturn([$this->child(5, 2), $this->child(6, 2)]);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($this->guardian(2));
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$this->assertTrue($svc->lookup('Emma', 'Mustermann', '2014-03-02')['found']);
	}

	public function testLookupInvalidInput(): void {
		$svc = $this->service();
		$this->expectException(ApiException::class);
		$svc->lookup('Emma', '', '2014-03-02');
	}

	public function testResolveFamilyWithToken(): void {
		$svc = $this->service();
		$token = $svc->issueLookupToken(5, 2);
		$child = $this->child(5, 2);
		$guardian = $this->guardian(2);
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($child);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($guardian);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$r = $svc->resolveFamily(['lookup_token' => $token, 'consent' => true], '2027-08-01', time());
		$this->assertSame($child, $r['child']);
		$this->assertSame($guardian, $r['guardian']);
		$this->assertFalse($r['email_match']);
		$this->assertGreaterThan(time(), $child->getPurgeAfter());
	}

	public function testResolveFamilyWithTokenKeepsStoredEmail(): void {
		$token = $this->service()->issueLookupToken(5, 2);
		$child = $this->child(5, 2);
		$guardian = $this->guardian(2);
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($child);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturn($guardian);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$svc->resolveFamily([
			'lookup_token' => $token,
			'guardian' => ['email' => 'neu@example.org', 'mobile' => '0170 9999999'],
		], null, time());
		// Die E-Mail bleibt die gespeicherte Kennung; andere Kontaktangaben dürfen sich ändern.
		$this->assertSame('max@example.org', $guardian->getEmail());
		$this->assertSame('0170 9999999', $guardian->getMobile());
	}

	public function testResolveFamilyBadToken(): void {
		$svc = $this->service();
		$this->expectException(ApiException::class);
		$svc->resolveFamily(['lookup_token' => 'bogus'], null, time());
	}

	public function testResolveFamilyCreatesNewWithEmailMatch(): void {
		$newG = null;
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('insert')->willReturnCallback(function ($g) use (&$newG) { $g->setId(9); $newG = $g; return $g; });
		$gm->method('findByEmail')->willReturn($this->guardian(2));
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('insert')->willReturnCallback(function ($c) { $c->setId(7); return $c; });
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm]);
		$r = $svc->resolveFamily([
			'consent' => true,
			'child' => ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02'],
			'guardian' => ['name' => 'Max Mustermann', 'email' => 'max@example.org'],
		], '2027-08-01', time());
		$this->assertTrue($r['email_match']);
		$this->assertNotNull($r['merge_token']);
		$this->assertSame(
			['child_id' => 7, 'provisional_guardian_id' => 9, 'existing_guardian_id' => 2],
			$svc->verifyMergeToken($r['merge_token'])
		);
		$this->assertSame(9, $r['guardian']->getId());
		$this->assertSame('emmamustermann', $r['child']->getNameNorm());
	}

	public function testResolveFamilyWithoutFamilyData(): void {
		$svc = $this->service();
		$r = $svc->resolveFamily(['name' => 'x'], null, time());
		$this->assertNull($r['child']);
		$this->assertFalse($r['email_match']);
	}

	public function testMergeGuardians(): void {
		$child = $this->child(7, 9);
		$from = $this->guardian(9);
		$into = $this->guardian(2);
		$reg = new Registration();
		$reg->setId(50);
		$reg->setGuardianId(9);

		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($child);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturnCallback(fn ($id) => match ($id) { 9 => $from, 2 => $into });
		$gm->expects($this->once())->method('delete')->with($from);
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findForGuardian')->willReturn([$reg]);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'regMapper' => $rm]);
		$r = $svc->mergeGuardians(7, 9, 2);
		$this->assertTrue($r['verified']);
		$this->assertSame(2, $child->getGuardianId());
		$this->assertSame(2, $reg->getGuardianId());
	}

	public function testMergeMovesSiblingsOfTheSameBooking(): void {
		$child = $this->child(7, 9);
		$sibling = $this->child(8, 9);
		$sibling->setNameNorm('tommustermann');
		$from = $this->guardian(9);
		$into = $this->guardian(2);
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($child);
		$cm->method('findForGuardian')->willReturnCallback(fn (int $g) => $g === 9 ? [$this->child(7, 9), $sibling] : []);
		$cm->expects($this->exactly(2))->method('update');
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturnCallback(fn ($id) => match ($id) { 9 => $from, 2 => $into });
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findForGuardian')->willReturn([]);
		$this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'regMapper' => $rm])->mergeGuardians(7, 9, 2);
		$this->assertSame(2, $child->getGuardianId());
		$this->assertSame(2, $sibling->getGuardianId());
	}

	/**
	 * Führt Familie 9 in Familie 2 zusammen.
	 * @return array{0: Guardian, 1: string} bestehende Familie und Audit-Aktion
	 */
	private function mergeWithContacts(array $existing, array $provisional): array {
		$from = $this->guardian(9);
		$from->applyEmergencyContacts($provisional);
		$into = $this->guardian(2);
		$into->applyEmergencyContacts($existing);
		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('find')->willReturn($this->child(7, 9));
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('find')->willReturnCallback(static fn ($id) => match ($id) { 9 => $from, 2 => $into });
		$gm->expects($this->once())->method('update')->with($into);
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findForGuardian')->willReturn([]);
		$action = '';
		$audit = $this->createMock(\OCA\Leiterrunde\Service\AuditService::class);
		$audit->expects($this->once())->method('diff')->willReturnCallback(static function ($type, $id, $before, $after) use (&$action): void {
			$action = $after['_action'];
		});
		$this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'regMapper' => $rm, 'audit' => $audit])->mergeGuardians(7, 9, 2);
		return [$into, $action];
	}

	private static function contact(string $name, string $phone): array {
		return ['name' => $name, 'phone' => $phone];
	}

	public function testMergeAppendsEmergencyContacts(): void {
		$a = self::contact('Oma', '0170 1');
		$b = self::contact('Opa', '0170 2');
		$c = self::contact('Tante', '0170 3');
		$d = self::contact('Oma', '0170 4');
		[$into, $action] = $this->mergeWithContacts([$a, $b], [$c, $d]);
		$this->assertSame([$a, $b, $c, $d], $into->emergencyContacts());
		$this->assertSame('merged:9', $action);
	}

	public function testMergeSkipsDuplicateAndEmptyEmergencyContacts(): void {
		$a = self::contact('Änne Muster', '+49 170 1234567');
		$at = self::contact('Kontakt AT', '+43 1 234567');
		$de = self::contact('Kontakt AT', '0431 234567');
		[$into, $action] = $this->mergeWithContacts([$a, $at], [
			self::contact(' änne muster ', '0170/1234567'),
			self::contact('Änne Muster', '0049 170 123-4567'),
			self::contact('Änne Muster', '+49 (0)170 1234567'),
			self::contact(' ', ''),
			$de,
			$de,
		]);
		$this->assertSame([$a, $at, $de], $into->emergencyContacts());
		$this->assertSame('merged:9', $action);
	}

	public function testMergeFillsEmptyMainEmergencyContact(): void {
		$a = self::contact('Oma', '0170 1');
		$b = self::contact('Opa', '0170 2');
		[$into] = $this->mergeWithContacts([], [$a, $b]);
		$this->assertSame('Oma', $into->getEmergencyName());
		$this->assertSame('0170 1', $into->getEmergencyPhone());
		$this->assertSame([$a, $b], $into->emergencyContacts());

		// Nur weitere Kontakte vorhanden: der eigene rückt vor dem neuen auf.
		[$into] = $this->mergeWithContacts([self::contact('', ''), $a], [$b]);
		$this->assertSame('Oma', $into->getEmergencyName());
		$this->assertSame([$a, $b], $into->emergencyContacts());
	}

	public function testMergeRespectsEmergencyContactLimit(): void {
		$own = array_map(static fn (int $i) => self::contact('Eigen ' . $i, '0170 ' . $i), range(1, FamilyService::MAX_EMERGENCY_CONTACTS - 1));
		$new = array_map(static fn (int $i) => self::contact('Neu ' . $i, '0171 ' . $i), range(1, 3));
		[$into, $action] = $this->mergeWithContacts($own, [$own[0], ...$new]);
		$this->assertSame([...$own, $new[0]], $into->emergencyContacts());
		$this->assertSame('merged:9;emergency_contacts_dropped:2', $action);
	}

	public function testPurgeDueAnonymizesAndDeletes(): void {
		$child = $this->child(5, 2);
		$reg = new Registration();
		$reg->setId(50);
		$reg->setName('Emma Mustermann');
		$reg->setEmail('max@example.org');
		$reg->setPhone('123');
		$reg->setData('{"swim":"Bronze"}');
		$reg->setChildId(5);
		$reg->setGuardianId(2);

		$cm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findDueForPurge')->willReturn([$child]);
		$cm->expects($this->once())->method('delete')->with($child);
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('findDueForPurge')->willReturn([$this->guardian(2)]);
		$gm->expects($this->once())->method('delete');
		$rm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class);
		$rm->method('findForChild')->willReturn([$reg]);
		$rm->method('findForGuardian')->willReturn([]);
		$am = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper::class);
		$am->expects($this->once())->method('deleteForChild')->with(5);
		$svc = $this->service(['childMapper' => $cm, 'guardianMapper' => $gm, 'regMapper' => $rm, 'presaleAccessMapper' => $am]);
		$r = $svc->purgeDue(time());
		$this->assertSame(['children' => 1, 'guardians' => 1], $r);
		$this->assertSame('(gelöscht)', $reg->getName());
		$this->assertNull($reg->getEmail());
		$this->assertSame('{}', $reg->getData());
		$this->assertNull($reg->getChildId());
	}

	public function testResolveFamilyRejectsOverlongGuardianPhone(): void {
		$svc = $this->service();
		$this->expectException(ApiException::class);
		$svc->resolveFamily([
			'child' => ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02'],
			'guardian' => ['name' => 'Max Mustermann', 'phone' => str_repeat('1', 101)],
		], '2027-08-01', time());
	}

	public function testResolveFamilyRejectsInvalidChildBirthdate(): void {
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('insert')->willReturnCallback(static function ($g) { $g->setId(9); return $g; });
		$svc = $this->service(['guardianMapper' => $gm]);
		$this->expectException(ApiException::class);
		$svc->resolveFamily([
			'child' => ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-02-30'],
			'guardian' => ['name' => 'Max Mustermann'],
		], '2027-08-01', time());
	}

	public function testResolveFamilyRejectsOverlongNormalizedChildName(): void {
		$gm = $this->createMock(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('insert')->willReturnCallback(static function ($g) { $g->setId(9); return $g; });
		$svc = $this->service(['guardianMapper' => $gm]);
		$this->expectException(ApiException::class);
		$svc->resolveFamily([
			'child' => [
				'first_name' => str_repeat('a', 200),
				'last_name' => str_repeat('b', 100),
				'birthdate' => '2014-03-02',
			],
			'guardian' => ['name' => 'Max Mustermann'],
		], '2027-08-01', time());
	}

	public function testSameFamilyNeedsEmailSurnameAndAddress(): void {
		$stored = $this->guardian(2, false);
		$stored->setStreet('Musterstraße');
		$stored->setHouseNumber('5a');
		$stored->setZip('45657');
		$gm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper::class);
		$gm->method('findAllByEmail')->willReturn([$stored]);
		$cm = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\ChildMapper::class);
		$cm->method('findForGuardian')->willReturn([$this->child(7, 2)]);
		$svc = $this->service(['guardianMapper' => $gm, 'childMapper' => $cm]);
		$form = ['name' => 'Erika Mustermann', 'email' => 'Max@example.org', 'street' => 'Musterstr.', 'house_number' => '5 a', 'zip' => '45657', 'city' => 'X'];
		$tom = ['first_name' => 'Tom', 'last_name' => 'Mustermann', 'birthdate' => '2016-01-01'];
		$emma = ['first_name' => 'Emma', 'last_name' => 'Mustermann', 'birthdate' => '2014-03-02'];

		$this->assertSame(['guardians' => [2], 'children' => []], $svc->sameFamily(null, $form, $tom, time()));
		$this->assertSame(['guardians' => [2], 'children' => [7]], $svc->sameFamily(null, $form, $emma, time()), 'the child itself is no sibling');
		foreach ([['name' => 'Erika Beispiel'], ['house_number' => '6'], ['zip' => '45658']] as $other) {
			$this->assertSame([], $svc->sameFamily(null, $other + $form, $tom, time())['guardians']);
		}
		$this->assertSame(['guardians' => [], 'children' => []], $svc->sameFamily(null, null, $tom, time()));
	}
}
