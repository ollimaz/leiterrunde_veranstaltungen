<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Service\TaskService;
use OCP\Server;

/**
 * Names from the current task list of the core app for placeholders such as
 * {vorstand} in texts.
 */
class TaskNames {
	/** Shown on the website if nobody has the task, or if the placeholder does not exist. */
	public const NOBODY = 'zurzeit nicht besetzt';
	private const PATTERN = '/\{([a-z][a-z0-9_-]{1,39})\}/i';

	/** @return array<string, array{title: string, names: list<string>}> */
	public function all(): array {
		// Core apps before 0.0.18 have no task list.
		return class_exists(TaskService::class) ? Server::get(TaskService::class)->namesForTexts() : [];
	}

	public static function used(string $text): bool {
		return preg_match(self::PATTERN, $text) === 1;
	}

	public function fill(string $text): string {
		if (!self::used($text)) {
			return $text;
		}
		$all = $this->all();
		return (string)preg_replace_callback(self::PATTERN, static fn (array $m) => self::join($all[mb_strtolower($m[1])]['names'] ?? []), $text);
	}

	/** "A, B und C" @param list<string> $names */
	private static function join(array $names): string {
		$last = array_pop($names);
		if ($last === null) {
			return self::NOBODY;
		}
		return $names === [] ? $last : implode(', ', $names) . ' und ' . $last;
	}
}
