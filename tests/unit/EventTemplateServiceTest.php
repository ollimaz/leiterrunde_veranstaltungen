<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use PHPUnit\Framework\TestCase;

class EventTemplateServiceTest extends TestCase {
	private function svc(): EventTemplateService {
		return new EventTemplateService();
	}

	public function testAllExpectedTemplatesExist(): void {
		$ids = array_column($this->svc()->list(), 'id');
		foreach (['ferienfreizeit_kids', 'ferienfreizeit_youth', 'zeltlager', 'kinderwochenende', 'monatsaktion', 'custom'] as $id) {
			$this->assertContains($id, $ids);
		}
	}

	public function testAudiences(): void {
		$list = [];
		foreach ($this->svc()->list() as $t) {
			$list[$t['id']] = $t['audience'];
		}
		$this->assertSame('kids', $list['ferienfreizeit_kids']);
		$this->assertSame('youth', $list['ferienfreizeit_youth']);
		$this->assertSame('both', $list['zeltlager']);
		$this->assertSame('kids', $list['kinderwochenende']);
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

	public function testZeltlagerHasTentWish(): void {
		$t = $this->svc()->get('zeltlager');
		$this->assertContains('tent_wish', array_column($t['reg_fields'], 'key'));
	}

	public function testApplyToFillsDefaults(): void {
		$e = new Event();
		$this->svc()->applyTo($e, 'zeltlager', [], '2027-07-01');
		$this->assertSame('zeltlager', $e->getEventType());
		$this->assertSame('both', $e->getAudience());
		$this->assertSame('Jugendzeltlager 2027', $e->getTitle());
		$this->assertSame('2027-07-14', $e->getEndDate());
		$this->assertSame(60, $e->getCapacity());
		$this->assertNotEmpty(json_decode($e->getRegFields(), true));
	}

	public function testApplyToKeepsProvidedValues(): void {
		$e = new Event();
		$e->setTitle('Eigener Titel');
		$this->svc()->applyTo($e, 'monatsaktion', ['title' => true, 'capacity' => true], '2027-05-10');
		$this->assertSame('Eigener Titel', $e->getTitle());
		$this->assertNull($e->getCapacity());
		$this->assertNull($e->getEndDate());
	}

	public function testApplyToUnknownTemplateIsNoop(): void {
		$e = new Event();
		$this->svc()->applyTo($e, 'gibtsnicht', [], '2027-05-10');
		$this->assertSame('custom', $e->getEventType());
	}
}
