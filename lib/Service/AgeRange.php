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
 * Age range of an event. The age on the first day counts. A person outside
 * the range can still register; the team sees a note and decides.
 */
class AgeRange {
	public const YOUNG = 'young';
	public const OLD = 'old';
	private const MAX = 120;

	/** Age in full years on a day, null if a date is missing or invalid. */
	public static function ageOn(?string $birthdate, ?string $day): ?int {
		$born = self::date($birthdate);
		$on = self::date($day);
		return $born === null || $on === null || $born > $on ? null : $born->diff($on)->y;
	}

	/** YOUNG, OLD or null when the age fits or cannot be checked. */
	public static function check(Event $event, ?int $age): ?string {
		if ($age === null) {
			return null;
		}
		if ($event->getAgeMin() !== null && $age < $event->getAgeMin()) {
			return self::YOUNG;
		}
		return $event->getAgeMax() !== null && $age > $event->getAgeMax() ? self::OLD : null;
	}

	public static function validate(?int $min, ?int $max): void {
		foreach ([$min, $max] as $v) {
			if ($v !== null && ($v < 0 || $v > self::MAX)) {
				throw new ApiException('Invalid age', 422);
			}
		}
		if ($min !== null && $max !== null && $min > $max) {
			throw new ApiException('The minimum age is higher than the maximum age', 422);
		}
	}

	private static function date(?string $v): ?\DateTimeImmutable {
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$v);
		return $d !== false && $d->format('Y-m-d') === $v ? $d : null;
	}
}
