<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

/**
 * May photos of a child be taken and shown? Until 0.0.48 this was an ordinary
 * question of the form. Now every registration has it, with these answers.
 *
 * Families choose whether photos may be public. That the team takes photos for
 * the families of the event is not a question, the form says so. NO is for families
 * who object: the team notes it, and it stays from earlier answers.
 */
final class PhotoConsent {
	public const PUBLIC = 'public';
	public const INTERNAL = 'internal';
	public const NO = 'no';
	public const ALL = [self::PUBLIC, self::INTERNAL, self::NO];
	/** What families can choose. Shown to them, so always German like the rest of the website. */
	public const LABELS = [
		self::PUBLIC => 'Ja, auch öffentlich',
		self::INTERNAL => 'Nur intern',
	];
	/** The question in the built-in field sets, and for plugins that do not know the consents yet. */
	public const KEY = 'photo_consent';

	/** The question as an ordinary field. */
	public static function field(): array {
		return ['key' => self::KEY, 'label' => 'Fotoerlaubnis', 'type' => 'select', 'required' => true, 'options' => array_values(self::LABELS)];
	}

	/**
	 * Is this field the question for the photo consent? A selection with a "no" whose
	 * choices are all clear; "Foto-Workshop: ja/nein" is something else.
	 */
	public static function isField(mixed $f): bool {
		if (!is_array($f)) {
			return false;
		}
		if (($f['key'] ?? null) === self::KEY) {
			return true;
		}
		$label = (string)($f['label'] ?? '');
		if (($f['type'] ?? null) !== 'select' || !preg_match('/foto|photo|bild/iu', $label)
			|| !preg_match('/erlaub|freigab|einwillig|genehmig|recht|zustimm|einverst|verwend|nutzung|veröffentlich/iu', $label)) {
			return false;
		}
		$options = array_values((array)($f['options'] ?? []));
		$answers = array_map(static fn ($o) => self::answer((string)$o, self::hasInternal($options)), $options);
		return !in_array(null, $answers, true) && in_array(self::NO, $answers, true) && count(array_unique($answers)) > 1;
	}

	/** Can families choose "only internal"? Otherwise a plain "yes" does not say how far it goes. */
	public static function hasInternal(array $options): bool {
		foreach ($options as $o) {
			if (preg_match('/\b(intern\w*|nur)\b/iu', (string)$o)) {
				return true;
			}
		}
		return false;
	}

	/** The meaning of an answer in the words of the team; null if it is not clear. */
	public static function answer(string $text, bool $hasInternal): ?string {
		$text = trim($text);
		return match (true) {
			in_array($text, self::ALL, true) => $text,
			(bool)preg_match('/^(nein|no|nicht|keine?)\b/iu', $text) => self::NO,
			(bool)preg_match('/\b(intern\w*|nur)\b/iu', $text) => self::INTERNAL,
			(bool)preg_match('/^(ja|yes|erlaubt|einverstanden|öffentlich)\b/iu', $text) =>
				$hasInternal || preg_match('/öffentlich/iu', $text) ? self::PUBLIC : self::INTERNAL,
			default => null,
		};
	}
}
