<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;

/** Optional text of the team that the family reads in the email. */
class Reason {
	public const MAX_LEN = 500;

	/** Free text can name health or family matters: it is stored with the record, but never in the change log. */
	private const FIELDS = ['reject_reason' => 1, 'cancel_reason' => 1, 'member_reject_reason' => 1];

	/** @throws ApiException */
	public static function clean(?string $reason): ?string {
		$reason = trim((string)preg_replace('/[^\P{Cc}\n]+/u', ' ', str_replace(["\r\n", "\r"], "\n", (string)$reason)));
		if (mb_strlen($reason) > self::MAX_LEN) {
			throw new ApiException('The reason is too long (max 500 characters)', 422);
		}
		return $reason === '' ? null : $reason;
	}

	/** @param array<string, mixed> $fields */
	public static function withoutText(array $fields): array {
		return array_diff_key($fields, self::FIELDS);
	}
}
