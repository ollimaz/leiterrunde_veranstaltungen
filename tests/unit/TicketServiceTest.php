<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Service\TicketService;
use PHPUnit\Framework\TestCase;

class TicketServiceTest extends TestCase {
	public function testKeepsFixedIdsAndGivesExtrasAnId(): void {
		$list = TicketService::validate([
			['id' => 'sibling', 'label' => '', 'price' => 60],
			['id' => 'member', 'label' => 'KJ-Mitglied', 'price' => '45.5'],
			['label' => 'Tagesgast', 'price' => 10],
		]);
		$this->assertSame(['id' => 'sibling', 'label' => '', 'price' => '60.00'], $list[0]);
		$this->assertSame('45.50', $list[1]['price']);
		$this->assertMatchesRegularExpression('/^t[0-9a-f]{8}$/', $list[2]['id']);
		$this->assertSame($list, TicketService::validate($list));
		$this->assertSame([], TicketService::validate(null));
	}

	/** @dataProvider invalidLists */
	public function testRejectsInvalidLists(mixed $list): void {
		$this->expectException(ApiException::class);
		TicketService::validate($list);
	}

	public static function invalidLists(): array {
		return [
			'no price' => [[['label' => 'A']]],
			'negative' => [[['label' => 'A', 'price' => -1]]],
			'no name' => [[['label' => ' ', 'price' => 1]]],
			'twice' => [[['id' => 'member', 'price' => 1], ['id' => 'member', 'price' => 2]]],
			'too many' => [array_fill(0, 13, ['label' => 'A', 'price' => 1])],
			'no list' => ['nope'],
		];
	}

	public function testFind(): void {
		$e = new Event();
		$e->setFee('80');
		$e->setTickets('[{"id":"sibling","label":"","price":"60.00"}]');
		$this->assertSame('80.00', TicketService::find($e, 'regular')['price']);
		$this->assertSame('80.00', TicketService::find($e, '')['price']);
		$this->assertSame('60.00', TicketService::find($e, 'sibling')['price']);
		$this->assertNull(TicketService::find($e, 'member'));
		$this->assertNull(TicketService::find(new Event(), 'regular')['price']);
	}
}
