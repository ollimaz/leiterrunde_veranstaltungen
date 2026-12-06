<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class EventTemplateServiceTest extends TestCase {
	private function svc(): EventTemplateService {
		$appConfig = new class implements IAppConfig {
			public array $values = [];
			public function getValueString(string $app, string $key, string $default = '', bool $lazy = false): string {
				return $this->values[$app . '/' . $key] ?? $default;
			}
			public function setValueString(string $app, string $key, string $value, bool $sensitive = false): void {
				$this->values[$app . '/' . $key] = $value;
			}
		};
		return new EventTemplateService(new ModuleConfigService($appConfig));
	}

	private function validTemplate(array $override = []): array {
		return array_merge([
			'label' => 'Testfreizeit',
			'audience' => 'kids',
			'duration_days' => 4,
			'title_suggestion' => 'Testfreizeit %Y',
			'capacity' => 12,
			'fee' => 42.5,
			'reg_deadline_offset' => -10,
			'reg_fields' => [['key' => 'comments', 'label' => 'Bemerkungen', 'type' => 'text', 'required' => false]],
			'milestones' => [['label' => 'Zuschuss beantragen', 'kind' => 'subsidy', 'offset_days' => -30, 'amount' => 100, 'notes' => null]],
		], $override);
	}

	public function testAllExpectedTemplatesExist(): void {
		$ids = array_column($this->svc()->list(), 'id');
		foreach (['ferienfreizeit_kids', 'ferienfreizeit_youth', 'zeltlager', 'kinderwochenende', 'monatsaktion', 'custom'] as $id) {
			$this->assertContains($id, $ids);
		}
	}

	public function testAudiencesAndDurations(): void {
		$list = [];
		foreach ($this->svc()->list() as $t) {
			$list[$t['id']] = $t;
		}
		$this->assertSame('kids', $list['ferienfreizeit_kids']['audience']);
		$this->assertSame('youth', $list['ferienfreizeit_youth']['audience']);
		$this->assertSame('both', $list['zeltlager']['audience']);
		$this->assertSame(13, $list['ferienfreizeit_kids']['duration_days']);
		$this->assertSame(2, $list['zeltlager']['duration_days']);
		$this->assertSame(0, $list['monatsaktion']['duration_days']);
	}

	public function testRegFieldsValidSchema(): void {
		foreach ($this->svc()->list() as $t) {
			foreach ($t['reg_fields'] as $f) {
				$this->assertArrayHasKey('key', $f);
				$this->assertArrayHasKey('label', $f);
				$this->assertContains($f['type'], ['text', 'email', 'number', 'date', 'select']);
				$this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $f['key']);
				if ($f['type'] === 'select') {
					$this->assertNotEmpty($f['options']);
				}
			}
		}
	}

	public function testZeltlagerHasTentWishAndTimeline(): void {
		$t = $this->svc()->get('zeltlager');
		$this->assertContains('tent_wish', array_column($t['reg_fields'], 'key'));
		$this->assertContains('subsidy', array_column($t['milestones'], 'kind'));
	}

	public function testApplyToFillsDefaults(): void {
		$e = new Event();
		$this->svc()->applyTo($e, 'zeltlager', [], '2027-07-01');
		$this->assertSame('zeltlager', $e->getEventType());
		$this->assertSame('both', $e->getAudience());
		$this->assertSame('Zeltlager 2027', $e->getTitle());
		$this->assertSame('2027-07-03', $e->getEndDate());
		$this->assertSame('2027-06-10', $e->getRegDeadline());
		$this->assertSame(60, $e->getCapacity());
		$this->assertNotEmpty(json_decode($e->getRegFields(), true));
	}

	public function testApplyToKeepsProvidedValues(): void {
		$e = new Event();
		$e->setTitle('Eigener Titel');
		$this->svc()->applyTo($e, 'monatsaktion', ['title' => true, 'capacity' => true], '2027-05-10');
		$this->assertSame('Eigener Titel', $e->getTitle());
		$this->assertNull($e->getCapacity());
		$this->assertSame('2027-05-10', $e->getEndDate());
	}

	public function testApplyToUnknownTemplateIsNoop(): void {
		$e = new Event();
		$this->svc()->applyTo($e, 'gibtsnicht', [], '2027-05-10');
		$this->assertSame('custom', $e->getEventType());
	}

	public function testCustomTemplateRoundtrip(): void {
		$svc = $this->svc();
		$tpl = $svc->save('testfreizeit', $this->validTemplate());
		$this->assertFalse($tpl['builtin']);
		$this->assertSame('Testfreizeit', $svc->get('testfreizeit')['label']);

		$e = new Event();
		$svc->applyTo($e, 'testfreizeit', [], '2027-08-01');
		$this->assertSame('2027-08-05', $e->getEndDate());
		$this->assertSame('2027-07-22', $e->getRegDeadline());
		$this->assertSame('42.50', $e->getFee());
		$this->assertSame(12, $e->getCapacity());
	}

	public function testBuiltinOverrideAndReset(): void {
		$svc = $this->svc();
		$svc->save('monatsaktion', $this->validTemplate(['label' => 'Monatsaktion angepasst']));
		$tpl = $svc->get('monatsaktion');
		$this->assertTrue($tpl['builtin']);
		$this->assertTrue($tpl['customized']);
		$this->assertSame('Monatsaktion angepasst', $tpl['label']);
		$svc->delete('monatsaktion');
		$this->assertSame('Monatsaktion', $svc->get('monatsaktion')['label']);
	}

	public function testSuggestIdIsSafeAndUnique(): void {
		$svc = $this->svc();
		$svc->save('testfreizeit', $this->validTemplate());
		$this->assertSame('testfreizeit_2', $svc->suggestId('Testfreizeit'));
		$this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $svc->suggestId('Ferienfreizeit äöü'));
	}

	public function testRejectsInvalidTemplate(): void {
		$this->expectException(ApiException::class);
		$this->svc()->save('bad id!', $this->validTemplate());
	}

	public function testRejectsInvalidMilestoneDefinition(): void {
		$this->expectException(ApiException::class);
		$this->svc()->save('testfreizeit', $this->validTemplate([
			'milestones' => [['label' => 'x', 'kind' => 'bogus', 'offset_days' => -1]],
		]));
	}
}
