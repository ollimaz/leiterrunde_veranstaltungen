<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;

/**
 * Ticket types of an event. The regular ticket always exists and costs the
 * event fee. Reduced tickets are optional per event: "sibling" for every
 * further child of a family, "member" for confirmed members, and up to
 * MAX_EXTRA tickets that anyone may choose.
 */
class TicketService {
	public const REGULAR = 'regular';
	public const SIBLING = 'sibling';
	public const MEMBER = 'member';
	public const MAX_EXTRA = 10;
	public const MAX_LABEL = 100;
	public const MAX_PRICE = 99999.99;

	/**
	 * Check the ticket list from the event form.
	 * @return list<array{id: string, label: string, price: string}>
	 */
	public static function validate(mixed $tickets): array {
		if (is_string($tickets)) {
			$tickets = $tickets === '' ? [] : (json_decode($tickets, true) ?? false);
		}
		if ($tickets === null) {
			return [];
		}
		if (!is_array($tickets) || count($tickets) > self::MAX_EXTRA + 2) {
			throw new ApiException('Invalid ticket types', 422);
		}
		$out = [];
		foreach ($tickets as $t) {
			if (!is_array($t) || !is_scalar($t['label'] ?? '') || !is_numeric($t['price'] ?? null)) {
				throw new ApiException('Every ticket type needs a name and a price', 422);
			}
			$id = is_string($t['id'] ?? null) ? $t['id'] : '';
			$label = trim((string)($t['label'] ?? ''));
			$price = (float)$t['price'];
			if ($price < 0 || $price > self::MAX_PRICE) {
				throw new ApiException('Invalid ticket price', 422);
			}
			$fixed = in_array($id, [self::SIBLING, self::MEMBER], true);
			if (($label === '' && !$fixed) || mb_strlen($label) > self::MAX_LABEL) {
				throw new ApiException('Every ticket type needs a name and a price', 422);
			}
			if (!$fixed && !preg_match('/^t[0-9a-f]{8}$/', $id)) {
				$id = 't' . bin2hex(random_bytes(4));
			}
			if (isset($out[$id])) {
				throw new ApiException('Duplicate ticket type', 422);
			}
			$out[$id] = ['id' => $id, 'label' => $label, 'price' => number_format($price, 2, '.', '')];
		}
		return array_values($out);
	}

	/** @return list<array{id: string, label: string, price: string}> reduced and extra tickets, without the regular one */
	public static function configured(Event $event): array {
		$list = json_decode((string)$event->getTickets(), true);
		return is_array($list) ? array_values(array_filter($list, static fn ($t) => is_array($t) && isset($t['id'], $t['price']))) : [];
	}

	/**
	 * Ticket of the event with its current price, or null if the event does
	 * not offer it. An empty label means "use the default name".
	 * @return ?array{id: string, label: string, price: ?string}
	 */
	public static function find(Event $event, string $id): ?array {
		if ($id === self::REGULAR || $id === '') {
			$fee = $event->getFee();
			return ['id' => self::REGULAR, 'label' => '', 'price' => $fee === null ? null : number_format((float)$fee, 2, '.', '')];
		}
		foreach (self::configured($event) as $t) {
			if ($t['id'] === $id) {
				return ['id' => $id, 'label' => (string)($t['label'] ?? ''), 'price' => (string)$t['price']];
			}
		}
		return null;
	}
}
