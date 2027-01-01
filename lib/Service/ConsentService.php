<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\ConsentTextMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;

/**
 * What families agree to with every registration: conditions of participation,
 * privacy notice, health data and photos. The team writes the texts once for all
 * events. Each registration remembers which wording the family saw.
 */
class ConsentService {
	public const MAX_TEXT = 30000;
	/** JSON {field key: whether "only internal" was a choice} of the questions that MovePhotoConsent removed. */
	public const MOVED_KEYS = 'photo_consent_keys';
	/** Hash of the privacy notice with the names as the website last got it. */
	private const PRIVACY_SHOWN = 'consent_privacy_shown';

	/** [ ] marks the words the website links. */
	private const TERMS = 'Ich akzeptiere die [Teilnahmebedingungen] und melde auch im Namen weiterer Sorgeberechtigter an.';
	private const PRIVACY = 'Ich stimme zu, dass ihr unsere Angaben für diese Anmeldung und die Veranstaltung speichert und verwendet. Mehr dazu steht in den [Datenschutzhinweisen].';
	private const HEALTH = 'Ich willige ein, dass ihr die Gesundheitsangaben aus dieser Anmeldung für die Betreuung bei der Veranstaltung speichert und verwendet. Die Einwilligung kann ich jederzeit widerrufen.';
	private const PHOTOS = 'Dürfen wir Fotos von %s auch öffentlich zeigen?';
	private const PHOTO_HINT = 'Bei unseren Veranstaltungen machen wir Fotos für die angemeldeten Familien und das Team. Das ist mit „Nur intern“ gemeint. Öffentlich heißt: zum Beispiel Website, soziale Medien und Presse. Die Antwort ist freiwillig, hat keinen Einfluss auf die Teilnahme und lässt sich jederzeit für die Zukunft ändern. Ihr möchtet gar keine Fotos von eurem Kind? Dann sagt uns bitte Bescheid.';

	private const HEALTH_KEYS = ['allergies', 'medication', 'health_notes'];
	private const HEALTH_WORDS = '/allerg|unverträglich|medika|gesundheit|krank|impf|diabet|asthma|behinder|medizin/iu';

	/** @var array<string, array> conditions by version */
	private array $seen = [];

	public function __construct(
		private ModuleConfigService $config,
		private ConsentTextMapper $texts,
		private TaskNames $names,
		private EventMapper $events,
	) {
	}

	/** @return array{terms_url: string, terms_text: string, privacy_url: string, privacy_text: string, privacy_names: object, photo_hint: string, photo_hint_default: string} */
	public function settings(): array {
		return [
			'terms_url' => $this->config->get('consent_terms_url'),
			'terms_text' => $this->config->get('consent_terms_text'),
			'privacy_url' => $this->config->get('consent_privacy_url'),
			'privacy_text' => $this->config->get('consent_privacy_text'),
			'privacy_names' => (object)$this->names->all(),
			'photo_hint' => $this->config->get('consent_photo_hint'),
			'photo_hint_default' => self::PHOTO_HINT,
		];
	}

	/** @return bool whether something changed that the website has to know */
	public function save(array $in): bool {
		$new = [
			'consent_terms_url' => self::url($in['terms_url'] ?? ''),
			'consent_terms_text' => self::text($in['terms_text'] ?? '', self::MAX_TEXT),
			'consent_privacy_url' => self::url($in['privacy_url'] ?? ''),
			'consent_privacy_text' => self::text($in['privacy_text'] ?? '', self::MAX_TEXT),
			'consent_photo_hint' => self::text($in['photo_hint'] ?? '', 1000),
		];
		$changed = false;
		$old = [$this->config->get('consent_terms_url'), $this->config->get('consent_terms_text')];
		if ([$new['consent_terms_url'], $new['consent_terms_text']] !== $old) {
			$this->config->set('consent_terms_changed_at', (string)time());
			$this->config->set('consent_terms_push', '1');
			// The first version is no change that anybody has to hear about.
			$this->config->set('consent_terms_notice', $old === ['', ''] || ($new['consent_terms_url'] . $new['consent_terms_text']) === '' ? '' : 'open');
		}
		$old = [$this->config->get('consent_privacy_url'), $this->config->get('consent_privacy_text')];
		if ([$new['consent_privacy_url'], $new['consent_privacy_text']] !== $old) {
			$shown = fn (string $url, string $text): array => [$url, $url !== '' ? '' : $this->names->fill($text)];
			if (($new['consent_privacy_url'] . $new['consent_privacy_text']) === '') {
				$this->config->set('consent_privacy_notice', '');
			} elseif ($old !== ['', ''] && $shown(...$old) !== $shown($new['consent_privacy_url'], $new['consent_privacy_text'])) {
				// Not for a placeholder in place of the same name: families read the same as before.
				$this->config->set('consent_privacy_notice', 'open');
			}
			$this->config->set('consent_privacy_changed_at', (string)time());
			$this->config->set('consent_terms_push', '1');
		}
		foreach ($new as $key => $value) {
			if ($this->config->get($key) !== $value) {
				$this->config->set($key, $value);
				$changed = true;
			}
		}
		return $this->refreshNames() || $changed;
	}

	/**
	 * The names in the privacy notice come from the task list of the core app and
	 * change there. This is no change of the text itself: the date of the notice
	 * stays, and families hear nothing.
	 * @return bool whether the website needs the text again
	 */
	public function refreshNames(): bool {
		if ($this->config->get('consent_privacy_url') !== '' || !TaskNames::used($this->config->get('consent_privacy_text'))) {
			return false;
		}
		$hash = $this->shownHash();
		if ($this->config->get(self::PRIVACY_SHOWN) === $hash) {
			return false;
		}
		$this->events->markPublishedForSync(); // the form shows the text, too
		$this->config->set('consent_terms_push', '1');
		$this->config->set(self::PRIVACY_SHOWN, $hash);
		return true;
	}

	private function shownHash(): string {
		return hash('sha256', $this->privacyPage()['text']);
	}

	/** Changes when an update changes what the form asks. */
	public static function wording(): string {
		return hash('sha256', (string)json_encode([self::TERMS, self::PRIVACY, self::HEALTH, self::PHOTOS, self::PHOTO_HINT, PhotoConsent::LABELS]));
	}

	public static function url(mixed $v): string {
		$v = is_scalar($v) ? trim((string)$v) : '';
		if ($v !== '' && (mb_strlen($v) > 500 || !preg_match('#^https?://[^\s<>"]+$#iD', $v) || filter_var($v, FILTER_VALIDATE_URL) === false)) {
			throw new ApiException('Please enter a complete address that starts with https://', 422);
		}
		return $v;
	}

	private static function text(mixed $v, int $max): string {
		$v = is_scalar($v) ? trim(str_replace(["\r\n", "\r"], "\n", (string)$v)) : '';
		if (mb_strlen($v) > $max) {
			throw new ApiException('One of the entries is too long', 422);
		}
		return $v;
	}

	/** What the page with the conditions on the website shows. @return array{text: string, changed_at: int} */
	public function termsPage(): array {
		return [
			// With a link, the conditions are somewhere else.
			'text' => $this->config->get('consent_terms_url') !== '' ? '' : $this->config->get('consent_terms_text'),
			'changed_at' => (int)$this->config->get('consent_terms_changed_at', '0'),
		];
	}

	/** What the page with the privacy notice on the website shows. @return array{text: string, changed_at: int} */
	public function privacyPage(): array {
		return [
			'text' => $this->config->get('consent_privacy_url') !== '' ? '' : $this->names->fill($this->config->get('consent_privacy_text')),
			'changed_at' => (int)$this->config->get('consent_privacy_changed_at', '0'),
		];
	}

	/** What a family agreed to. @return ?array null if it did not, or if nobody knows the wording */
	private function seen(Registration $r, string $what): ?array {
		$c = json_decode((string)$r->getConsents(), true);
		if (!is_array($c) || ($c[$what] ?? null) !== true || !is_string($c['version'] ?? null)) {
			return null;
		}
		return $this->seen[$c['version']] ??= json_decode((string)$this->texts->findVersion($c['version'])?->getContent(), true) ?? [];
	}

	/** Whether the family agreed to the privacy notice as it is now, apart from the names in it. */
	public function sawCurrentPrivacy(Registration $r): bool {
		$seen = $this->seen($r, 'privacy');
		if ($seen === null) {
			return false;
		}
		$url = $this->config->get('consent_privacy_url');
		// An address in the answer means that the website showed a page instead of the text.
		$page = json_decode((string)$r->getConsents(), true)['privacy_url'] ?? '';
		if ($url !== '' || $page !== '') {
			return $url !== '' && ($page ?: $seen['privacy']['url'] ?? '') === $url;
		}
		$shown = $seen['privacy_text'] ?? '';
		return $shown !== '' && (($seen['privacy_template'] ?? $shown) === $this->config->get('consent_privacy_text') || $shown === $this->privacyPage()['text']);
	}

	/** Whether the family agreed to the conditions as they are now. */
	public function sawCurrentTerms(Registration $r): bool {
		$seen = $this->seen($r, 'terms')['terms'] ?? null;
		if ($seen === null) {
			return false;
		}
		$url = $this->config->get('consent_terms_url');
		return ($seen['url'] ?? null) === $url && ($seen['text'] ?? null) === $this->termsPage()['text'];
	}

	/** For the push to the website. Remembers the wording, so that it can be shown later. */
	public function forEvent(Event $event): array {
		$own = (string)$event->getTermsUrl();
		$termsUrl = $own !== '' ? $own : $this->config->get('consent_terms_url');
		$termsText = $termsUrl !== '' ? '' : $this->config->get('consent_terms_text');
		$content = [
			// Without conditions there is nothing to accept.
			'terms' => $termsUrl === '' && $termsText === '' ? null : ['label' => self::TERMS, 'url' => $termsUrl, 'text' => $termsText],
			// Without an address the website links its own privacy page. If there is none, it leaves out the sentence with [ ].
			'privacy' => ['label' => self::PRIVACY, 'url' => $this->config->get('consent_privacy_url')],
			'health' => ['label' => self::HEALTH],
			'photos' => [
				'label' => self::PHOTOS,
				'hint' => $this->config->get('consent_photo_hint') ?: self::PHOTO_HINT,
				'options' => PhotoConsent::LABELS,
			],
		];
		// Not part of 'privacy': plugins before 3.20.0 would show the text under the name of the conditions.
		$privacyText = $this->privacyPage()['text'];
		if ($privacyText !== '') {
			$content['privacy_text'] = $privacyText;
		}
		$json = (string)json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$version = substr(hash('sha256', $json), 0, 32);
		// The text before the names were filled in tells a new name from a new text.
		$template = $this->config->get('consent_privacy_text');
		$this->texts->remember($version, $privacyText === '' || $privacyText === $template ? $json
			: (string)json_encode($content + ['privacy_template' => $template], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time());
		$content['photos']['options'] = array_map(static fn (string $id, string $label) => ['id' => $id, 'label' => $label],
			array_keys(PhotoConsent::LABELS), array_values(PhotoConsent::LABELS));
		$content['health']['fields'] = array_column(self::healthFields($event), 'key');
		return ['version' => $version] + $content;
	}

	/** The fields of the form, for every plugin: old ones ask for the photos there, new ones leave this field out. */
	public static function withPhotoField(array $fields): array {
		return [...array_values(array_filter($fields, static fn ($f) => !is_array($f) || ($f['key'] ?? null) !== PhotoConsent::KEY)), PhotoConsent::field()];
	}

	/** @return list<array> questions whose answers are about health */
	public static function healthFields(Event $event): array {
		$fields = json_decode((string)$event->getRegFields(), true);
		return array_values(array_filter(is_array($fields) ? $fields : [], static fn ($f) => is_array($f)
			&& (in_array($f['key'] ?? null, self::HEALTH_KEYS, true) || preg_match(self::HEALTH_WORDS, (string)($f['label'] ?? '')))));
	}

	/**
	 * Store what the website sent. Never refuses a registration: what is missing or
	 * unclear counts as not agreed. An answer that is already stored stays, because
	 * the team may have changed it since.
	 */
	public function receive(Registration $r, array $reg, Event $event): void {
		$data = json_decode((string)$r->getData(), true);
		$old = is_array($data) ? $this->takeOldAnswer($data, $event) : null;
		if ($old !== null) {
			$r->setData((string)json_encode((object)$data, JSON_UNESCAPED_UNICODE));
		}
		if ($r->getConsents() !== null || $r->getPhotoConsent() !== null) {
			return;
		}
		$in = is_array($reg['consents'] ?? null) ? $reg['consents'] : null;
		if ($in === null) {
			if ($old !== null) {
				self::setOldAnswer($r, $old, $r->getCreatedAt());
			}
			return;
		}
		$out = ['at' => is_int($in['at'] ?? null) && $in['at'] > 0 && $in['at'] <= time() + 300 ? $in['at'] : time()];
		if (is_string($in['version'] ?? null) && preg_match('/^[0-9a-f]{32}$/D', $in['version'])) {
			$out['version'] = $in['version'];
		}
		foreach (['terms', 'privacy', 'health'] as $k) {
			if (($in[$k] ?? null) === true) {
				$out[$k] = true;
			}
		}
		if (is_string($in['privacy_url'] ?? null) && mb_strlen($in['privacy_url']) <= 500 && preg_match('#^https?://#i', $in['privacy_url'])) {
			$out['privacy_url'] = $in['privacy_url'];
		}
		if (in_array($in['photos'] ?? null, PhotoConsent::ALL, true)) {
			$out['photos'] = $in['photos'];
			$r->setPhotoConsent($in['photos']);
		}
		$r->setConsents((string)json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Answers to the question from before 0.0.48, for example from an older plugin.
	 * @return ?array{text: string, answer: ?string}
	 */
	private function takeOldAnswer(array &$data, Event $event): ?array {
		$keys = json_decode($this->config->get(self::MOVED_KEYS, '{}'), true);
		$keys = (is_array($keys) ? $keys : []) + [PhotoConsent::KEY => true];
		$fields = json_decode((string)$event->getRegFields(), true);
		$asked = array_column(is_array($fields) ? $fields : [], 'key');
		$found = null;
		foreach ($keys as $key => $hasInternal) {
			if (!array_key_exists($key, $data) || in_array($key, $asked, true)) {
				continue;
			}
			$text = is_scalar($data[$key]) ? (string)$data[$key] : '';
			unset($data[$key]);
			$found ??= ['text' => $text, 'answer' => PhotoConsent::answer($text, (bool)$hasInternal)];
		}
		return $found;
	}

	/** @param array{text: string, answer: ?string} $old */
	public static function setOldAnswer(Registration $r, array $old, int $at): void {
		if ($old['text'] === '') {
			return;
		}
		$r->setPhotoConsent($old['answer']);
		$r->setConsents((string)json_encode(['at' => $at, 'photo_text' => mb_substr($old['text'], 0, 200)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	/** The team notes what a family said later, for example that it withdraws the consent. */
	public static function change(Registration $r, string $answer, string $uid, int $now): void {
		if (!in_array($answer, PhotoConsent::ALL, true)) {
			throw new ApiException('Invalid photo consent', 422);
		}
		if ($answer === $r->getPhotoConsent()) {
			return;
		}
		$consents = json_decode((string)$r->getConsents(), true);
		$consents = is_array($consents) ? $consents : [];
		$consents['photo_changed'] = ['at' => $now, 'by' => $uid];
		$r->setConsents((string)json_encode($consents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$r->setPhotoConsent($answer);
	}
}
