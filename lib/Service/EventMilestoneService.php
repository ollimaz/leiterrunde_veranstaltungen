<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;

class EventMilestoneService {
	public const KINDS = ['deadline', 'subsidy', 'milestone'];
	/** The day the event is archived. One per event, set by EventArchiveService. */
	public const ARCHIVE = 'archive';
	public const STATUSES = ['open', 'in_progress', 'done', 'cancelled'];

	private static function stringInput(mixed $value, string $error): string {
		if ($value === null) {
			return '';
		}
		if (!is_scalar($value)) {
			throw new ApiException($error, 422);
		}
		return (string)$value;
	}

	private static function validDate(string $value): bool {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		return $date !== false && $date->format('Y-m-d') === $value;
	}

	/** Validate and normalize one user supplied milestone. */
	public function validate(array $input): array {
		$label = trim(self::stringInput($input['label'] ?? '', 'Invalid milestone label'));
		if ($label === '' || mb_strlen($label) > 200) {
			throw new ApiException('Invalid milestone label', 422);
		}
		$dueDate = self::stringInput($input['due_date'] ?? '', 'Invalid date: %s');
		if (!self::validDate($dueDate)) {
			throw new ApiException('Invalid date: %s', 422, ['due_date']);
		}
		$kind = self::stringInput($input['kind'] ?? 'deadline', 'Invalid milestone kind');
		if (!in_array($kind, self::KINDS, true)) {
			throw new ApiException('Invalid milestone kind', 422);
		}
		$status = self::stringInput($input['status'] ?? 'open', 'Invalid milestone status');
		if (!in_array($status, self::STATUSES, true)) {
			throw new ApiException('Invalid milestone status', 422);
		}
		$amount = null;
		if (($input['amount'] ?? null) !== null && $input['amount'] !== '') {
			if (!is_numeric($input['amount']) || (float)$input['amount'] < 0 || (float)$input['amount'] > 1000000) {
				throw new ApiException('Invalid milestone amount', 422);
			}
			$amount = number_format((float)$input['amount'], 2, '.', '');
		}
		if ($kind !== 'subsidy') {
			$amount = null;
		}
		$notes = trim(self::stringInput($input['notes'] ?? '', 'Milestone notes too long'));
		if (mb_strlen($notes) > 2000) {
			throw new ApiException('Milestone notes too long', 422);
		}
		return [
			'label' => $label,
			'kind' => $kind,
			'due_date' => $dueDate,
			'amount' => $amount,
			'status' => $status,
			'notes' => $notes === '' ? null : $notes,
		];
	}

	public function fill(EventMilestone $milestone, array $data): void {
		$milestone->setLabel($data['label']);
		$milestone->setKind($data['kind']);
		$milestone->setDueDate($data['due_date']);
		$milestone->setAmount($data['amount']);
		$milestone->setStatus($data['status']);
		$milestone->setNotes($data['notes']);
	}

	/**
	 * Instantiate the milestone definitions of a template relative to the event start.
	 * @return EventMilestone[]
	 */
	public function materialize(Event $event, array $definitions, EventMilestoneMapper $mapper): array {
		$start = \DateTimeImmutable::createFromFormat('!Y-m-d', $event->getStartDate());
		if ($start === false) {
			return [];
		}
		$out = [];
		foreach ($definitions as $definition) {
			if (!is_array($definition) || !isset($definition['label'], $definition['offset_days'])) {
				continue;
			}
			$offset = (int)$definition['offset_days'];
			$milestone = new EventMilestone();
			$milestone->setEventId((int)$event->getId());
			$milestone->setLabel((string)$definition['label']);
			$milestone->setKind(in_array(($definition['kind'] ?? 'deadline'), self::KINDS, true) ? (string)$definition['kind'] : 'deadline');
			$milestone->setDueDate($start->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d'));
			$milestone->setAmount(isset($definition['amount']) && is_numeric($definition['amount']) ? number_format((float)$definition['amount'], 2, '.', '') : null);
			$milestone->setStatus('open');
			$milestone->setNotes(isset($definition['notes']) && trim((string)$definition['notes']) !== '' ? trim((string)$definition['notes']) : null);
			$milestone->setCreatedAt(time());
			$milestone->setUpdatedAt(time());
			$out[] = $mapper->insert($milestone);
		}
		return $out;
	}
}
