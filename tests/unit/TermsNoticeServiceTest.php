<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMail;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\TermsNoticeService;
use PHPUnit\Framework\TestCase;

class TermsNoticeServiceTest extends TestCase {
	private const NOW = 1798740000; // 2026-12-31
	/** @var array<string, string> */
	private array $config = ['consent_terms_notice' => 'open', 'consent_terms_changed_at' => '500', 'consent_terms_page' => 'https://example.org/tb/'];
	/** @var array<string, array> stored emails by request id */
	private array $created = [];
	private ?int $failAt = null;

	private static function event(int $id, string $start, string $status = 'published', ?string $terms = null): Event {
		$e = new Event();
		$e->setId($id);
		$e->setTitle('Aktion ' . $id);
		$e->setStartDate($start);
		$e->setStatus($status);
		$e->setTermsUrl($terms);
		return $e;
	}

	private function service(): TermsNoticeService {
		$events = $this->createStub(EventMapper::class);
		$events->method('findAll')->willReturn([
			self::event(2, '2027-07-01'), self::event(1, '2027-02-01'), self::event(3, '2026-12-01'),
			self::event(4, '2027-03-01', 'cancelled'), self::event(5, '2027-03-01', 'published', 'https://example.org/own'),
		]);
		$people = [
			1 => [[11, 'a@example.org'], [12, 'A@example.org'], [13, 'b@example.org'], [14, null], [99, 'neu@example.org']],
			2 => [[21, 'a@example.org'], [22, 'c@example.org']],
			3 => [[31, 'past@example.org']], 4 => [[41, 'x@example.org']], 5 => [[51, 'y@example.org']],
		];
		$mail = $this->createStub(EventMailService::class);
		$mail->method('candidates')->willReturnCallback(static fn (Event $e) => array_map(static function (array $p) {
			$r = new Registration();
			$r->setId($p[0]);
			return ['registration' => $r, 'email' => $p[1], 'guardian' => ''];
		}, $people[$e->getId()]));
		$mail->method('create')->willReturnCallback(function (Event $e, array $in): EventMail {
			if ($this->failAt === $e->getId()) {
				throw new \RuntimeException('database');
			}
			$this->created[$in['request_id']] ??= ['event' => $e->getId()] + $in;
			$m = new EventMail();
			$m->setId($e->getId() * 100);
			return $m;
		});
		$mails = $this->createStub(EventMailMapper::class);
		$mails->method('findByRequest')->willReturnCallback(fn (string $r) => isset($this->created[$r]) ? new EventMail() : null);
		$consents = $this->createStub(ConsentService::class);
		$consents->method('sawCurrentTerms')->willReturnCallback(static fn (Registration $r) => $r->getId() === 99);
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $d = '') => ($this->config[$k] ?? '') === '' ? $d : $this->config[$k]);
		$config->method('set')->willReturnCallback(function (string $k, string $v): void {
			$this->config[$k] = $v;
		});
		return new TermsNoticeService($consents, $config, $events, $mails, $mail);
	}

	private function refused(int $status, callable $fn): void {
		try {
			$fn();
			$this->fail('not refused');
		} catch (ApiException $e) {
			$this->assertSame($status, $e->getStatus());
		}
	}

	public function testCountsEachFamilyOnceWithItsFirstComingEvent(): void {
		$s = $this->service()->state(self::NOW);
		$this->assertSame([3, 1], [$s['families'], $s['no_email']]);
		$this->assertSame([['title' => 'Aktion 1', 'families' => 2], ['title' => 'Aktion 2', 'families' => 1]], $s['events']);
	}

	public function testWritesToEachFamilyOnce(): void {
		$s = $this->service();
		$this->assertSame(['families' => 3, 'mails' => [100, 200]], $s->send('Neu: {Preise}', 3, 500, 'team', null, self::NOW));
		$sent = array_values($this->created);
		$this->assertSame([[1, [11, 12, 13]], [2, [22]]], array_map(static fn (array $c) => [$c['event'], $c['registration_ids']], $sent));
		$this->assertStringContainsString("Neu: (Preise)\n", $sent[0]['body']);
		$this->assertStringContainsString('https://example.org/tb/', $sent[0]['body']);
		$this->assertFalse($s->state(self::NOW)['open']);
		$this->assertSame(['at' => self::NOW, 'families' => 3], $s->state(self::NOW)['last']);
		$this->refused(409, fn () => $s->send('Neu', 3, 500, 'team', null, self::NOW));
	}

	public function testContinuesAfterAnInterruption(): void {
		$s = $this->service();
		$this->failAt = 2;
		try {
			$s->send('Neu', 3, 500, 'team', null, self::NOW);
			$this->fail('not interrupted');
		} catch (\RuntimeException) {
			$this->assertTrue($s->state(self::NOW)['open']);
		}
		$this->failAt = null;
		$s->send('Neu', 3, 500, 'team', null, self::NOW);
		$this->assertCount(2, $this->created);
	}

	public function testRefusesWhatTheTeamDidNotConfirm(): void {
		$s = $this->service();
		$this->refused(422, fn () => $s->send(' ', 3, 500, 'team', null, self::NOW));
		$this->refused(409, fn () => $s->send('Neu', 2, 500, 'team', null, self::NOW));
		$this->refused(409, fn () => $s->send('Neu', 3, 499, 'team', null, self::NOW));
		$this->config['consent_terms_page'] = '';
		$this->refused(422, fn () => $s->send('Neu', 3, 500, 'team', null, self::NOW));
		$s->dismiss();
		$this->refused(409, fn () => $s->send('Neu', 3, 500, 'team', null, self::NOW));
		$this->assertSame([], $this->created);
	}
}
