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
 * Placeholders in emails, written like {ort}. Some are filled in from the
 * event or the registration. Any other name is a field of its own that the
 * team fills in per event, for example {treffpunkt}. The fields in AUTO have a
 * value already, from the team of the event or the settings; what is entered
 * for an event replaces it there.
 *
 * {wenn vortreffen} ... {ende vortreffen} is a section that the team switches
 * on per event. The switch is stored like a field, with the name "wenn vortreffen".
 */
final class MailText {
	public const MAX_SUBJECT = 200;
	public const MAX_BODY = 8000;
	private const MAX_VALUE = 2000;
	/** At the end of every email to a family, also of those from the website, unless the team wrote its own. */
	public const FOOTER = 'Diese E-Mail ist nur für die angeschriebene Familie bestimmt und enthält persönliche Daten. Falls du sie irrtümlich bekommen hast, sag uns bitte kurz Bescheid und lösche sie.';
	private const PATTERN = '/\{([\p{L}\p{N}][\p{L}\p{N} _-]{0,39})\}/u';
	/** Known from the bank account that the team picked for the event. */
	public const BANK = ['konto', 'kontoinhaber', 'iban', 'bic', 'bank'];
	/** Own fields that are filled in by themselves unless the event has its own value. */
	public const AUTO = ['leitung', 'leitung mail', 'versicherung', 'fotolink', 'fotogalerie'];
	/** Known from the event itself. */
	private const EVENT = ['veranstaltung', 'zeitraum', 'beginn', 'ende', 'ort', 'beschreibung', 'absender', ...self::BANK];
	/** Known from the registrations of the family; only in messages from Nextcloud. */
	private const FAMILY = ['kind', 'eltern', 'beitrag', 'familie'];
	/** The website fills these in, because it sends the confirmation. */
	private const WEBSITE = ['kind', 'zahlung', 'überweisung', 'familie', 'widerruf', 'kontakt'];
	private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

	private const SECTION = '/\{wenn ([\p{L}\p{N}][\p{L}\p{N} _-]{0,34})\}\n?(.*?)\{ende \1\}\n?/isu';

	/** Keep the sections that are switched on and drop the others. @param array<string, string> $fields */
	public static function sections(string $text, array $fields): string {
		$out = (string)preg_replace_callback(self::SECTION, static fn (array $m) => isset($fields['wenn ' . mb_strtolower($m[1])]) ? $m[2] : '', $text);
		return $out === $text ? $text : (string)preg_replace('/\n{3,}/', "\n\n", $out);
	}

	/** @return string[] names of all placeholders in a text, in lower case */
	public static function used(string $text): array {
		preg_match_all(self::PATTERN, $text, $m);
		return array_values(array_unique(array_map(static fn (string $n) => mb_strtolower($n), $m[1])));
	}

	/** @return string[] names the team can use without filling them in */
	public static function known(bool $confirmation): array {
		return array_merge(self::EVENT, $confirmation ? self::WEBSITE : self::FAMILY);
	}

	/** @return string[] fields of its own */
	public static function own(string $text): array {
		return array_values(array_diff(self::used($text), self::EVENT, self::FAMILY, self::WEBSITE));
	}

	/** Known placeholders that do not exist in this kind of email. @return string[] */
	public static function wrongKind(string $text, bool $confirmation): array {
		return array_values(array_diff(self::used($text), self::own($text), self::known($confirmation)));
	}

	/** @param array<string, string> $values names without a value stay as they are */
	public static function fill(string $text, array $values): string {
		// One pass: braces inside a value are not replaced again.
		return (string)preg_replace_callback(self::PATTERN, static fn (array $m) => $values[mb_strtolower($m[1])] ?? $m[0], $text);
	}

	/** @return array<string, string> own fields of the event */
	public static function fields(Event $event): array {
		$v = json_decode((string)$event->getMailFields(), true);
		return is_array($v) ? array_map('strval', $v) : [];
	}

	/** @param array<string, string> $context from MailContext @return array<string, string> without empty ones */
	public static function eventValues(Event $event, array $context): array {
		$end = (string)$event->getEndDate();
		$from = self::date($event->getStartDate());
		$to = self::date($end === '' ? $event->getStartDate() : $end);
		return array_filter(array_map('trim', self::fields($event) + [
			'veranstaltung' => $event->getTitle(),
			'zeitraum' => $from === $to ? $from : $from . ' bis ' . $to,
			'beginn' => $from,
			'ende' => $to,
			'ort' => (string)$event->getLocation(),
			'beschreibung' => (string)$event->getDescription(),
		] + $context), static fn (string $v) => $v !== '');
	}

	/**
	 * The special confirmation for the website, with everything filled in that
	 * belongs to the event. null: the website sends its usual confirmation.
	 * That also happens while a value is missing, so no family sees a gap.
	 * @return ?array{subject: string, body: string}
	 */
	public static function confirmation(Event $event, array $context): ?array {
		$own = self::confirmationText($event);
		if ($own === null || self::missing($own['subject'] . $own['body'], $event, $context) !== []) {
			return null;
		}
		$values = self::eventValues($event, $context);
		return [
			'subject' => self::line(self::fill($own['subject'], $values)),
			'body' => self::fill(self::sections($own['body'], $values), $values),
		];
	}

	/** @return ?array{subject: string, body: string} as written, with placeholders */
	public static function confirmationText(Event $event): ?array {
		$v = json_decode((string)$event->getMailConfirmation(), true);
		return is_array($v) && isset($v['subject'], $v['body']) ? ['subject' => (string)$v['subject'], 'body' => (string)$v['body']] : null;
	}

	/** Placeholders of the event that are used but have no value yet. @return string[] */
	public static function missing(string $text, Event $event, array $context): array {
		return array_values(array_diff(self::used(self::sections($text, self::fields($event))), self::FAMILY, self::WEBSITE, array_keys(self::eventValues($event, $context))));
	}

	/** @return array{subject: string, body: string} */
	public static function validate(string $subject, string $body): array {
		$subject = self::line($subject);
		$body = trim(str_replace(["\r\n", "\r"], "\n", $body));
		if ($subject === '' || $body === '') {
			throw new ApiException('Subject and text are required', 422);
		}
		if (mb_strlen($subject) > self::MAX_SUBJECT || mb_strlen($body) > self::MAX_BODY) {
			throw new ApiException('The text is too long', 422);
		}
		// Without its counterpart or inside another one, a section would show up in the email.
		$all = (string)preg_replace_callback(self::SECTION, static fn (array $m) => $m[2], $body);
		if (preg_match('/\{(wenn|ende) [^{}\n]*\}/iu', $subject . $all, $m)) {
			throw new ApiException('This section is not complete: %s', 422, [$m[0]]);
		}
		return ['subject' => $subject, 'body' => (string)preg_replace('/[^\P{Cc}\n\t]/u', '', $body)];
	}

	public static function confirmationUses(Event $event, string $name): bool {
		$own = self::confirmationText($event);
		return $own !== null && in_array($name, self::used($own['subject'] . $own['body']), true);
	}

	/** Email address of an event or a template; null for none. */
	public static function email(?string $address): ?string {
		$address = trim((string)$address);
		if ($address === '') {
			return null;
		}
		if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
			throw new ApiException('Please enter a valid email address', 422);
		}
		return $address;
	}

	/** A text for all events, such as the insurance. */
	public static function setting(string $text): string {
		$text = trim((string)preg_replace('/[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text)));
		if (mb_strlen($text) > self::MAX_VALUE) {
			throw new ApiException('The text is too long', 422);
		}
		return $text;
	}

	/** Merge new values into the fields of the event; an empty value removes the field. */
	public static function mergeFields(Event $event, array $values): string {
		$fields = self::fields($event);
		foreach ($values as $name => $value) {
			$name = mb_strtolower(trim((string)$name));
			if (!is_string($value) || self::own('{' . $name . '}') !== [$name] || mb_strlen($value) > self::MAX_VALUE) {
				throw new ApiException('Invalid value for a placeholder', 422);
			}
			$value = trim(str_replace(["\r\n", "\r"], "\n", $value));
			if ($value === '') {
				unset($fields[$name]);
			} else {
				$fields[$name] = $value;
			}
		}
		if (count($fields) > 50) {
			throw new ApiException('Too many placeholders', 422);
		}
		return (string)json_encode((object)$fields, JSON_UNESCAPED_UNICODE);
	}

	/** Subject lines must not contain line breaks. */
	public static function line(string $v): string {
		return trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $v));
	}

	public static function date(string $ymd): string {
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
		return $d === false ? '' : $d->format('j') . '. ' . self::MONTHS[(int)$d->format('n') - 1] . ' ' . $d->format('Y');
	}

	/** "Mia und Tom", "Mia, Tom und Lea". @param string[] $names */
	public static function names(array $names): string {
		$names = array_values(array_unique(array_filter(array_map([self::class, 'line'], $names))));
		$last = array_pop($names);
		return $names === [] ? (string)$last : implode(', ', $names) . ' und ' . $last;
	}

	/** Starting points that come with the app; the team saves its own versions. */
	public static function builtin(): array {
		return [
			['id' => 'confirmation', 'name' => 'Anmeldebestätigung mit allen Infos', 'subject' => 'Anmeldung bestätigt: {veranstaltung}', 'body' => "Hallo,\n\ndie Anmeldung für {kind} ist bestätigt. Wir freuen uns!\n\nVeranstaltung: {veranstaltung}\nZeitraum: {zeitraum}\nOrt: {ort}\n\nVerantwortliche Leitung: {leitung}\nE-Mail: {leitung mail}\n\nTreffpunkt und Abfahrt:\n{treffpunkt}\n\nRückkehr:\n{rückkehr}\n\nVersicherung:\n{versicherung}\n\n{zahlung}\n\n{familie}\n\n{kontakt}\n\nViele Grüße\n{absender}"],
			['id' => 'packing', 'name' => 'Packliste', 'subject' => 'Packliste: {veranstaltung}', 'body' => "Hallo {eltern},\n\nbald geht es los! Damit {kind} alles dabei hat, kommt hier die Packliste für {veranstaltung} ({zeitraum}):\n\n{packliste}\n\nBitte schreibt den Namen in Kleidung und Gepäck.\n\nBei Fragen antwortet einfach auf diese E-Mail.\n\nViele Grüße\n{absender}"],
			['id' => 'last-info', 'name' => 'Letzte Infos vor der Abfahrt', 'subject' => 'Letzte Infos: {veranstaltung}', 'body' => "Hallo {eltern},\n\nam {beginn} startet {veranstaltung}. Hier noch einmal das Wichtigste für {kind}:\n\nTreffpunkt und Abfahrt:\n{treffpunkt}\n\nRückkehr:\n{rückkehr}\n\nSo erreicht ihr uns unterwegs:\n{notfallnummer}\n\nEure Kontaktdaten könnt ihr hier prüfen:\n{familie}\n\nViele Grüße\n{absender}"],
			['id' => 'gallery', 'name' => 'Fotos ansehen', 'subject' => 'Fotos: {veranstaltung}', 'body' => "Hallo {eltern},\n\ndie Fotos von {veranstaltung} sind da! Hier könnt ihr sie ansehen und herunterladen:\n{fotogalerie}\n\nDer Link ist nur für die Familien. Bitte gebt ihn nicht weiter und stellt die Fotos nicht ins Internet.\n\nMöchtet ihr, dass wir ein Foto entfernen? Dann antwortet einfach auf diese E-Mail.\n\nViele Grüße\n{absender}"],
			['id' => 'photos', 'name' => 'Fotos hochladen', 'subject' => 'Eure Fotos: {veranstaltung}', 'body' => "Hallo {eltern},\n\nschön, dass {kind} bei {veranstaltung} dabei war!\n\nHabt ihr Fotos? Hier könnt ihr sie für uns hochladen, ohne Konto:\n{fotolink}\n\nNur unser Team sieht die Fotos, andere Familien nicht. Bitte ladet nur Bilder hoch, mit denen alle Abgebildeten einverstanden sind.\n\nViele Grüße\n{absender}"],
		];
	}
}
