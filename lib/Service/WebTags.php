<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;

/** Tags that lists on the website can ask for: [leiterrunde_veranstaltungen schlagwort="minis"]. */
class WebTags {
	private const MAX = 20;

	/** @return string[] */
	public static function split(?string $tags): array {
		return $tags === null || $tags === '' ? [] : explode(', ', $tags);
	}

	/** "Minis,  Zeltlager,minis" becomes "minis, zeltlager"; null without any tag. */
	public static function normalize(string $input): ?string {
		$tags = [];
		foreach (explode(',', $input) as $tag) {
			$tag = trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($tag)));
			if ($tag === '') {
				continue;
			}
			// Nothing that would end the shortcode or its quotation marks.
			if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N} _-]{0,39}$/Du', $tag)) {
				throw new ApiException('A tag has at most 40 letters, digits, spaces and hyphens', 422);
			}
			$tags[$tag] = true;
		}
		if (count($tags) > self::MAX) {
			throw new ApiException('Too many tags', 422);
		}
		return $tags === [] ? null : implode(', ', array_map('strval', array_keys($tags)));
	}
}
