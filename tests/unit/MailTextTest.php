<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use PHPUnit\Framework\TestCase;

class MailTextTest extends TestCase {
	private function event(array $fields = [], ?array $confirmation = null): Event {
		$e = new Event();
		$e->setTitle('Zeltlager');
		$e->setStartDate('2027-07-24');
		$e->setEndDate('2027-07-31');
		$e->setLocation('Büren');
		$e->setMailFields(json_encode($fields));
		$e->setMailConfirmation($confirmation === null ? null : json_encode($confirmation));
		return $e;
	}

	public function testConfirmationFillsEventAndLeavesTheRestToTheWebsite(): void {
		$text = ['subject' => 'Dabei: {Veranstaltung}', 'body' => "{kind}, {zeitraum}, {ort}\n{Versicherung}\n{zahlung}"];
		$this->assertSame(
			['subject' => 'Dabei: Zeltlager', 'body' => "{kind}, 24. Juli 2027 bis 31. Juli 2027, Büren\nMuster AG\n{zahlung}"],
			MailText::confirmation($this->event(['versicherung' => 'Muster AG'], $text), ['absender' => 'KJ'])
		);
	}

	public function testNoConfirmationWithGaps(): void {
		$event = $this->event([], ['subject' => 'x', 'body' => '{versicherung}']);
		$this->assertSame(['versicherung'], MailText::missing('{versicherung}', $event, ['absender' => 'KJ']));
		$this->assertNull(MailText::confirmation($event, ['absender' => 'KJ']));
		$this->assertNull(MailText::confirmation($this->event(), ['absender' => 'KJ']));
		$event = $this->event([], ['subject' => 'x', 'body' => '{ort}']);
		$event->setLocation(null);
		$this->assertNull(MailText::confirmation($event, ['absender' => 'KJ']));
	}

	public function testSections(): void {
		$body = "A\n\n{wenn Vortreffen}\nAm {vortreffen datum}\n{ende Vortreffen}\n\nB";
		$this->assertSame([], MailText::missing($body, $this->event(), ['absender' => 'KJ']), 'A section that is off needs no values');
		$this->assertSame("A\n\nB", MailText::sections($body, []));
		$on = ['wenn vortreffen' => 'ja'];
		$this->assertSame(['vortreffen datum'], MailText::missing($body, $this->event($on), ['absender' => 'KJ']));
		$this->assertSame("A\n\nAm {vortreffen datum}\n\nB", MailText::sections($body, $on));
	}

	public function testIncompleteSectionIsRefused(): void {
		foreach (["{wenn x}\na", "a\n{ende x}", "{wenn x}a{ende y}", "{wenn x}{wenn y}a{ende y}{ende x}"] as $body) {
			try {
				MailText::validate('s', $body);
				$this->fail('accepted: ' . $body);
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
		}
		$this->assertSame("{wenn x}a{ende x}", MailText::validate('s', "{wenn x}a{ende x}")['body']);
	}

	public function testValuesAreNotReplacedAgainAndSubjectsStayOnOneLine(): void {
		$this->assertSame('{ort} b', MailText::fill('{a} b', ['a' => '{ort}', 'ort' => 'x']));
		$this->assertSame('a Bcc: b', MailText::validate("a\r\nBcc: b", 'x')['subject']);
	}

	public function testFieldsMergeAndRejectKnownNames(): void {
		$event = $this->event(['alt' => '1', 'weg' => '2']);
		$this->assertSame(['alt' => '1', 'neu' => "a\nb"], json_decode(MailText::mergeFields($event, ['Neu' => "a\r\nb ", 'weg' => '']), true));
		$this->expectException(ApiException::class);
		MailText::mergeFields($event, ['ort' => 'x']);
	}

	public function testWrongKind(): void {
		$this->assertSame(['zahlung'], MailText::wrongKind('{zahlung} {kind} {eigenes}', false));
		$this->assertSame(['eltern'], MailText::wrongKind('{zahlung} {kind} {eltern}', true));
	}

	public function testBuiltinTemplatesAreUsable(): void {
		foreach (MailText::builtin() as $t) {
			MailText::validate($t['subject'], $t['body']);
			$this->assertSame([], MailText::wrongKind($t['subject'] . $t['body'], $t['id'] === 'confirmation'), $t['id']);
		}
	}

	public function testBankAccountFillsPlaceholders(): void {
		$account = ['holder' => 'Lagerkasse', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => '', 'bank' => ''];
		$context = MailContext::accountValues($account);
		$text = ['subject' => 'x', 'body' => '{konto}'];
		$this->assertSame("Kontoinhaber: Lagerkasse\nIBAN: DE89 3704 0044 0532 0130 00", MailText::confirmation($this->event([], $text), $context)['body']);
		// Without a choice or a value the family gets the usual confirmation.
		$this->assertNull(MailText::confirmation($this->event([], $text), MailContext::accountValues(null)));
		$this->assertSame(['bic'], MailText::missing('{iban} {bic}', $this->event(), $context));
		$this->assertSame([], MailText::own('{konto} {kontoinhaber} {iban} {bic} {bank}'));
	}
}
