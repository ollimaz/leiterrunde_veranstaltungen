<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplate;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailTemplateFollowService;
use PHPUnit\Framework\TestCase;

class MailTemplateFollowServiceTest extends TestCase {
	private const OLD = ['subject' => 'Alt', 'body' => 'Alter Text'];

	/** @var int[] */
	private array $saved = [];

	private function mail(int $id, string $subject, string $body): MailTemplate {
		$t = new MailTemplate();
		$t->setId($id);
		$t->setName('Vorlage ' . $id);
		$t->setSubject($subject);
		$t->setBody($body);
		return $t;
	}

	private function event(int $id, array $text = self::OLD, string $status = 'published', string $start = '2027-07-01', ?string $end = null, string $type = ''): Event {
		$e = new Event();
		$e->setId($id);
		$e->setTitle('Lager ' . $id);
		$e->setStatus($status);
		$e->setStartDate($start);
		$e->setEndDate($end);
		$e->setEventType($type);
		$e->setMailConfirmation((string)json_encode($text, JSON_UNESCAPED_UNICODE));
		return $e;
	}

	private function follow(array $events, string $body = 'Neuer Text'): array {
		$this->saved = [];
		$mapper = $this->createStub(EventMapper::class);
		$mapper->method('findWithConfirmation')->willReturn($events);
		$mapper->method('update')->willReturnCallback(function (Event $e) {
			$this->saved[] = $e->getId();
			return $e;
		});
		$mails = $this->createStub(MailTemplateMapper::class);
		$mails->method('findById')->willReturnCallback(fn (?int $id) => $id === 8 ? $this->mail(8, 'Alt', 'Alter Text') : null);
		$templates = $this->createStub(EventTemplateService::class);
		$templates->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
			'same' => ['mail_template_id' => 5],
			'twin' => ['mail_template_id' => 8],
			'deleted' => ['mail_template_id' => 99],
			default => null,
		});
		$context = $this->createStub(MailContext::class);
		$context->method('values')->willReturn([]);
		return (new MailTemplateFollowService($mapper, $mails, $templates, $context))
			->follow($this->mail(5, 'Alt', $body), self::OLD, '2027-01-10');
	}

	public function testOnlyUnchangedCopiesFollow(): void {
		$own = $this->event(2, ['subject' => 'Alt', 'body' => 'Eigener Text']);
		$copy = $this->event(1);
		$draft = $this->event(3, self::OLD, 'draft');
		$this->assertSame(['updated' => 2, 'incomplete' => []], $this->follow([$copy, $own, $draft]));
		$this->assertSame([1, 3], $this->saved);
		$this->assertSame('{"subject":"Alt","body":"Neuer Text"}', $copy->getMailConfirmation());
		$this->assertTrue($copy->getSyncPending());
		$this->assertFalse($draft->getSyncPending());
		$this->assertStringContainsString('Eigener Text', (string)$own->getMailConfirmation());
	}

	public function testFinishedAndArchivedEventsStay(): void {
		$this->follow([
			$this->event(1, self::OLD, 'published', '2027-01-01'),
			$this->event(2, self::OLD, 'archived'),
			$this->event(3, self::OLD, 'published', '2027-01-08', '2027-01-10'),
		]);
		$this->assertSame([3], $this->saved);
	}

	public function testTheTemplateOfTheEventDecidesBetweenEqualTexts(): void {
		$this->follow([
			$this->event(1, self::OLD, 'published', '2027-07-01', null, 'twin'),
			$this->event(2, self::OLD, 'published', '2027-07-01', null, 'same'),
			$this->event(3, self::OLD, 'published', '2027-07-01', null, 'deleted'),
		]);
		$this->assertSame([2, 3], $this->saved);
	}

	public function testEventsWithoutANeededValueAreNamed(): void {
		$this->assertSame(['updated' => 1, 'incomplete' => ['Lager 1']], $this->follow([$this->event(1)], 'Treffpunkt: {treffpunkt}'));
	}

	public function testNothingHappensWithoutANewText(): void {
		$this->assertSame(['updated' => 0, 'incomplete' => []], $this->follow([$this->event(1)], 'Alter Text'));
		$this->assertSame([], $this->saved);
	}
}
