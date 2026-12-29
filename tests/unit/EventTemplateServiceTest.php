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
		return new EventTemplateService(new ModuleConfigService($appConfig, $this->createStub(\OCP\IConfig::class)));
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

	public function testTagsAndVisibilityOfTheTemplateReachNewEvents(): void {
		$svc = $this->svc();
		$svc->save('alt', $this->validTemplate());
		$this->assertSame(['list', null], [$svc->get('alt')['web_visibility'], $svc->get('alt')['web_tags']]);

		$svc->save('minis', $this->validTemplate(['web_visibility' => 'tag', 'web_tags' => ' Minis, große  Fahrt,minis']));
		$event = new Event();
		$svc->applyTo($event, 'minis', [], '2027-07-01');
		$this->assertSame(['tag', 'minis, große fahrt'], [$event->getWebVisibility(), $event->getWebTags()]);

		// Built-in templates that nobody changed have no entry for this.
		$event = new Event();
		$svc->applyTo($event, 'zeltlager', [], '2027-07-01');
		$this->assertSame(['list', null], [$event->getWebVisibility(), $event->getWebTags()]);

		foreach ([['web_visibility' => 'tag'], ['web_visibility' => 'secret'], ['web_tags' => 'a"]'], ['web_tags' => ['x']]] as $bad) {
			try {
				$svc->normalize('minis', $this->validTemplate($bad));
				$this->fail('accepted ' . json_encode($bad));
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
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
		$this->assertNull($e->getContactEmail());

		$svc->save('testfreizeit', $this->validTemplate(['contact_email' => 'lager@example.org']));
		$svc->applyTo($e, 'testfreizeit', [], '2027-08-01');
		$this->assertSame('lager@example.org', $e->getContactEmail());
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

	public function testBuiltInTemplatesUseSharedSets(): void {
		$svc = $this->svc();
		$kids = $svc->get('ferienfreizeit_kids');
		$youth = $svc->get('ferienfreizeit_youth');
		$this->assertSame('overnight_core', $kids['reg_fields_set']);
		$this->assertSame('overnight_core', $youth['reg_fields_set']);
		$this->assertSame('freizeit_standard', $kids['milestone_set']);
		$this->assertSame('freizeit_standard', $youth['milestone_set']);
		$this->assertContains('allergies', array_column($kids['reg_fields'], 'key'));
		$this->assertContains('Zuschussantrag einreichen', array_column($kids['milestones'], 'label'));
		$this->assertSame([], $kids['own_reg_fields']);
		$this->assertSame([], $kids['own_milestones']);
	}

	public function testCustomPresetRoundtripAndCascade(): void {
		$svc = $this->svc();
		$svc->saveRegFieldSet('minors_core', [
			'label' => 'Minderjährige',
			'fields' => [['key' => 'pickup_person', 'label' => 'Abholung', 'type' => 'text', 'required' => true]],
		]);
		$svc->saveMilestoneSet('funding_standard', [
			'label' => 'Förderung',
			'milestones' => [['label' => 'Zuschuss beantragen', 'kind' => 'subsidy', 'offset_days' => -60, 'amount' => 200, 'notes' => null]],
		]);
		$svc->save('testfreizeit', $this->validTemplate([
			'reg_fields_set' => 'minors_core',
			'reg_fields' => [],
			'milestone_set' => 'funding_standard',
			'milestones' => [],
		]));
		$tpl = $svc->get('testfreizeit');
		$this->assertSame('minors_core', $tpl['reg_fields_set']);
		$this->assertContains('pickup_person', array_column($tpl['reg_fields'], 'key'));
		$this->assertContains('Zuschuss beantragen', array_column($tpl['milestones'], 'label'));

		$svc->saveRegFieldSet('minors_core', [
			'label' => 'Minderjährige',
			'fields' => [
				['key' => 'pickup_person', 'label' => 'Abholung', 'type' => 'text', 'required' => true],
				['key' => 'allergies', 'label' => 'Allergien', 'type' => 'text', 'required' => false],
			],
		]);
		$this->assertContains('allergies', array_column($svc->get('testfreizeit')['reg_fields'], 'key'));
	}

	public function testTemplateSpecificFieldOverridesSharedKey(): void {
		$svc = $this->svc();
		$svc->saveRegFieldSet('base_fields', [
			'label' => 'Basis',
			'fields' => [['key' => 'comments', 'label' => 'Optional', 'type' => 'text', 'required' => false]],
		]);
		$svc->save('testfreizeit', $this->validTemplate([
			'reg_fields_set' => 'base_fields',
			'reg_fields' => [['key' => 'comments', 'label' => 'Pflicht', 'type' => 'text', 'required' => true]],
		]));
		$fields = array_column($svc->get('testfreizeit')['reg_fields'], null, 'key');
		$this->assertTrue($fields['comments']['required']);
		$this->assertSame('Pflicht', $fields['comments']['label']);
	}

	public function testRejectsInvalidPresetReference(): void {
		$this->expectException(ApiException::class);
		$this->svc()->save('testfreizeit', $this->validTemplate(['reg_fields_set' => 'does_not_exist']));
	}

	public function testDeleteUsedPresetIsRejected(): void {
		$svc = $this->svc();
		$svc->saveRegFieldSet('used_fields', ['label' => 'Verwendet', 'fields' => []]);
		$svc->save('testfreizeit', $this->validTemplate(['reg_fields_set' => 'used_fields', 'reg_fields' => []]));
		$this->expectException(ApiException::class);
		$svc->deleteRegFieldSet('used_fields');
	}

	public function testUnusedPresetCanBeDeleted(): void {
		$svc = $this->svc();
		$svc->saveMilestoneSet('unused_milestones', ['label' => 'Unbenutzt', 'milestones' => []]);
		$svc->deleteMilestoneSet('unused_milestones');
		$this->assertNull($svc->getMilestoneSet('unused_milestones'));
	}

	public function testBuiltInPresetOverrideAndReset(): void {
		$svc = $this->svc();
		$base = $svc->getRegFieldSet('overnight_core');
		$svc->saveRegFieldSet('overnight_core', ['label' => 'Angepasst', 'fields' => []]);
		$this->assertTrue($svc->getRegFieldSet('overnight_core')['customized']);
		$svc->deleteRegFieldSet('overnight_core');
		$this->assertFalse($svc->getRegFieldSet('overnight_core')['customized']);
		$this->assertSame($base['label'], $svc->getRegFieldSet('overnight_core')['label']);
	}
}
