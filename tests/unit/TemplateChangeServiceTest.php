<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplate;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventMilestoneService;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCA\LeiterrundeVeranstaltungen\Service\TemplateChangeService;
use PHPUnit\Framework\TestCase;

class TemplateChangeServiceTest extends TestCase {
	private const TODAY = '2027-01-10';

	/** @var EventMilestone[] */
	private array $timeline = [];
	private array $template = [];
	private ?MailTemplate $mail = null;
	private bool $account = true;

	private function svc(): TemplateChangeService {
		$templates = $this->createStub(EventTemplateService::class);
		$templates->method('get')->willReturnCallback(fn (string $id) => match ($id) {
			'lager' => $this->template,
			'custom' => $this->template(['capacity' => null]),
			default => null,
		});
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturn('[{"key":"dietary","label":"Essen","type":"text"}]');
		$mails = $this->createStub(MailTemplateMapper::class);
		$mails->method('findById')->willReturnCallback(fn (?int $id) => $id === null ? null : $this->mail);
		$context = $this->createStub(MailContext::class);
		$context->method('account')->willReturnCallback(fn () => $this->account ? ['id' => 7] : null);
		$mapper = $this->createStub(EventMilestoneMapper::class);
		$mapper->method('findForEvent')->willReturnCallback(fn () => $this->timeline);
		$mapper->method('insert')->willReturnCallback(fn (EventMilestone $m) => $this->timeline[] = $m);
		$schedule = $this->createStub(ScheduleService::class);
		$schedule->method('applyPlan')->willReturn(3);
		return new TemplateChangeService($templates, $config, $mails, $context, $mapper, new EventMilestoneService(), $schedule);
	}

	private function template(array $override = []): array {
		return $override + ['label' => 'Lager', 'audience' => null, 'capacity' => 60, 'fee' => null, 'reg_deadline_offset' => null,
			'reg_fields' => [], 'milestones' => [], 'day_plan' => []];
	}

	private function event(): Event {
		$e = new Event();
		$e->setId(1);
		$e->setStartDate('2027-07-01');
		return $e;
	}

	/** @return array<string, bool> key => missing */
	private function found(Event $e): array {
		return array_column($this->svc()->changes($e, 'lager', self::TODAY), 'missing', 'key');
	}

	public function testMissingValuesAreToldApartFromDifferentOnes(): void {
		$this->template = $this->template(['fee' => '20.00', 'contact_email' => 'lager@example.org', 'reg_deadline_offset' => -21, 'bank_account_id' => 7]);
		$e = $this->event();
		$this->assertSame(['capacity' => true, 'fee' => true, 'bank_account_id' => true, 'contact_email' => true, 'reg_deadline' => true], $this->found($e));
		$e->setCapacity(40);
		$e->setFee('20');
		$e->setContactEmail('lager@example.org');
		$this->account = false; // deleted in the finance app
		$this->assertSame(['capacity' => false, 'reg_deadline' => true], $this->found($e));
		$e->setStartDate('2027-01-20'); // the deadline would be over already
		$this->assertSame(['capacity' => false], $this->found($e));
	}

	public function testOnlyChosenChangesAreTakenOver(): void {
		$this->template = $this->template(['fee' => '20.00']);
		$e = $this->event();
		$e->setCapacity(40);
		$this->svc()->apply($e, 'lager', ['fee'], self::TODAY);
		$this->assertSame([40, '20.00', 'lager'], [$e->getCapacity(), $e->getFee(), $e->getEventType()]);
		try {
			$this->svc()->apply($e, 'lager', ['fee'], self::TODAY);
			$this->fail('took over something that is no change any more');
		} catch (ApiException $ex) {
			$this->assertSame(409, $ex->getStatus());
		}
	}

	public function testTagsAreAddedAndVisibilityIsNeverPreselected(): void {
		$this->template = $this->template(['capacity' => null, 'web_visibility' => 'tag', 'web_tags' => 'minis, lager']);
		$e = $this->event();
		$e->setWebTags('lager, ausflug');
		$this->assertSame(['web_tags' => true, 'web_visibility' => false], $this->found($e));
		$this->svc()->apply($e, 'lager', ['web_tags'], self::TODAY);
		$this->assertSame(['lager, ausflug, minis', 'list'], [$e->getWebTags(), $e->getWebVisibility()]);
		$this->svc()->apply($e, 'lager', ['web_visibility'], self::TODAY);
		$this->assertSame([], $this->found($e));

		$this->expectException(ApiException::class);
		$this->svc()->apply($this->event(), 'lager', ['web_visibility'], self::TODAY);
	}

	public function testQuestionsOfTheEventStay(): void {
		$own = ['key' => 'own', 'label' => 'Eigene Frage', 'type' => 'text', 'required' => false];
		$swim = ['key' => 'swim', 'label' => 'Schwimmen', 'type' => 'select', 'required' => true, 'options' => ['ja', 'nein']];
		$food = ['key' => 'food', 'label' => 'Essen', 'type' => 'text', 'required' => false];
		$this->template = $this->template(['capacity' => null, 'reg_fields' => [['label' => 'Schwimmabzeichen'] + $swim, $food]]);
		$e = $this->event();
		$e->setRegFields((string)json_encode([$swim, $own]));
		$this->assertSame(['reg_fields' => true, 'reg_fields_changed' => false], $this->found($e));
		$labels = static fn () => array_column(json_decode($e->getRegFields(), true), 'label');
		$this->svc()->apply($e, 'lager', ['reg_fields'], self::TODAY);
		$this->assertSame(['Schwimmen', 'Eigene Frage', 'Essen'], $labels());
		$this->svc()->apply($e, 'lager', ['reg_fields_changed'], self::TODAY);
		$this->assertSame(['Schwimmabzeichen', 'Eigene Frage', 'Essen'], $labels());
	}

	public function testTimelineGetsOnlyNewEntriesThatAreNotOver(): void {
		$entry = static fn (string $label, int $offset) => ['label' => $label, 'kind' => 'deadline', 'offset_days' => $offset, 'amount' => null, 'notes' => null];
		$this->template = $this->template(['capacity' => null, 'milestones' => [$entry('Haus buchen', -30), $entry('Elternbrief', -14), $entry('Vorbei', -300)]]);
		$known = new EventMilestone();
		$known->setLabel('haus buchen ');
		$this->timeline = [$known];
		$new = $this->svc()->apply($this->event(), 'lager', ['milestones'], self::TODAY);
		$this->assertSame([['Elternbrief', '2027-06-17']], array_map(static fn ($m) => [$m->getLabel(), $m->getDueDate()], $new));
		$this->assertSame([], $this->found($this->event()));
	}

	public function testOwnConfirmationIsOnlyReplacedOnRequest(): void {
		$this->mail = new MailTemplate();
		$this->mail->setName('Lager');
		$this->mail->setSubject('Willkommen');
		$this->mail->setBody('Hallo');
		$this->template = $this->template(['capacity' => null, 'mail_template_id' => 3]);
		$e = $this->event();
		$this->assertSame(['mail_confirmation' => true], $this->found($e));
		$e->setMailConfirmation('{"subject":"Eigener","body":"Text"}');
		$this->assertSame(['mail_confirmation' => false], $this->found($e));
		$this->svc()->apply($e, 'lager', ['mail_confirmation'], self::TODAY);
		$this->assertSame([], $this->found($e));
	}

	public function testWithoutTemplateTheStandardFieldsCount(): void {
		$e = $this->event();
		$this->assertSame(['reg_fields'], array_column($this->svc()->changes($e, 'custom', self::TODAY), 'key'));
		$this->svc()->apply($e, 'custom', ['reg_fields'], self::TODAY);
		$this->assertSame('custom', $e->getEventType());
		$this->assertSame([], $this->svc()->changes($e, 'custom', self::TODAY));
		$this->expectException(ApiException::class);
		$this->svc()->changes($e, 'gone', self::TODAY);
	}
}
