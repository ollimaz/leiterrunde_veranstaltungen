<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Member;
use OCA\LeiterrundeVeranstaltungen\Db\MemberMapper;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use PHPUnit\Framework\TestCase;

class MemberListServiceTest extends TestCase {
	private MemberMapper $mapper;
	private EventMapper $events;
	private MembershipService $memberships;

	protected function setUp(): void {
		$this->mapper = $this->createMock(MemberMapper::class);
		$this->events = $this->createMock(EventMapper::class);
		$this->memberships = $this->createMock(MembershipService::class);
	}

	private function service(): MemberListService {
		return new MemberListService($this->mapper, $this->events, $this->memberships, $this->createMock(AuditService::class));
	}

	private function member(string $first, string $last, ?string $birthdate = null): Member {
		$m = new Member();
		$m->setFirstName($first);
		$m->setLastName($last);
		$m->setBirthdate($birthdate);
		return $m;
	}

	public function testParsesPastedAndExportedLists(): void {
		$rows = $this->service()->parse("\u{FEFF}Mitgliedsnr.;Vorname;Nachname;Geburtsdatum\r\n00 123;Mia;Müller;02.03.2014\r\n\r\nKJ-7;Tom;Kaya\r\n00 123;Mia;Müller;02.03.2014\r\n");
		$this->assertCount(2, $rows);
		$this->assertSame(['00 123', '123', '2014-03-02'], [$rows[0]->getMemberNumber(), $rows[0]->getNumberNorm(), $rows[0]->getBirthdate()]);
		$this->assertSame(['KJ7', null], [$rows[1]->getNumberNorm(), $rows[1]->getBirthdate()]);
		$this->assertSame('Müller', $this->service()->parse("1\tMia\tMüller")[0]->getLastName());
	}

	/** @dataProvider badLists */
	public function testNamesTheLineThatIsWrong(string $text): void {
		$this->expectException(ApiException::class);
		$this->service()->parse($text);
	}

	public static function badLists(): array {
		return [['1;Mia'], ['1;Mia;Müller;31.02.2014'], [';Mia;Müller'], [''], ['Nummer;Vorname;Nachname'], ["1;M\xfcller;A"]];
	}

	public function testNumberCountsOnlyWithTheRightPerson(): void {
		$this->mapper->method('findByNumber')->willReturnCallback(
			fn (string $n) => $n === '123' ? [$this->member('Max Moritz', 'Müller', '2014-03-02')] : []
		);
		$s = $this->service();
		$this->assertTrue($s->check('00123', 'Max', 'Mueller', '2014-03-02'));
		$this->assertTrue($s->check('123', 'max-emil', 'MÜLLER'));
		$this->assertFalse($s->check('123', 'Max', 'Müller', '2015-01-01'));
		$this->assertFalse($s->check('123', 'Mia', 'Müller', '2014-03-02'));
		$this->assertFalse($s->check('124', 'Max', 'Müller', '2014-03-02'));
		$this->assertFalse($s->check('', 'Max', 'Müller'));
		$this->assertFalse($s->check('123', '', ''));
	}

	public function testReplacingRevokesMembersThatLeftAndTellsTheWebsite(): void {
		$this->mapper->method('countAll')->willReturnOnConsecutiveCalls(0, 1, 1);
		$this->mapper->expects($this->once())->method('import')->with($this->countOf(1), true);
		$this->memberships->expects($this->once())->method('revokeListed')->willReturn(2);
		$this->events->expects($this->once())->method('markPublishedForSync');
		$this->assertSame(['imported' => 1, 'total' => 1, 'revoked' => 2], $this->service()->import('1;Mia;Müller', true));
	}
}
