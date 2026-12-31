<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\PhotoConsent;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Every registration asks for the photo consent now. The question that teams had
 * among the ordinary fields moves there, together with the answers, so that nobody
 * is asked twice. Only once: a field the team adds later stays.
 */
class MovePhotoConsent implements IRepairStep {
	private const DONE = 'photo_consent_moved';

	public function __construct(
		private IAppConfig $appConfig,
		private EventMapper $events,
		private RegistrationMapper $registrations,
	) {
	}

	public function getName(): string {
		return 'Leiterrunde Events: move the photo consent out of the registration fields';
	}

	public function run(IOutput $output): void {
		if ($this->config(self::DONE) !== '') {
			return;
		}
		$keys = [];
		foreach (['event_templates' => 'reg_fields', 'event_reg_field_sets' => 'fields'] as $config => $list) {
			$stored = json_decode($this->config($config), true);
			if (!is_array($stored)) {
				continue;
			}
			$changed = false;
			foreach ($stored as $id => $definition) {
				$fields = is_array($definition) ? ($definition[$list] ?? null) : null;
				if (is_array($fields) && ($rest = self::without($fields, $keys)) !== null) {
					$stored[$id][$list] = $rest;
					$changed = true;
				}
			}
			if ($changed) {
				$this->save($config, $stored);
			}
		}
		$default = json_decode($this->config('default_reg_fields'), true);
		if (is_array($default) && ($rest = self::without($default, $keys)) !== null) {
			$this->save('default_reg_fields', $rest);
		}

		$events = $answers = 0;
		foreach ($this->events->findAll(PHP_INT_MAX) as $event) {
			[$changed, $n] = $this->event($event, $keys);
			$events += $changed;
			$answers += $n;
		}
		// The website may still send answers under these keys until it has the new form.
		$this->save(ConsentService::MOVED_KEYS, (object)$keys);
		$this->events->markPublishedForSync();
		$this->appConfig->setValueString(Application::APP_ID, self::DONE, '1');
		$output->info($events . ' events and ' . $answers . ' answers moved');
	}

	/** @return array{0: int, 1: int} whether the event had the question, and the number of answers */
	private function event(Event $event, array &$keys): array {
		$fields = json_decode((string)$event->getRegFields(), true);
		$fields = is_array($fields) ? $fields : [];
		$own = [];
		$rest = self::without($fields, $own);
		// Answers stay under the key even if the team has removed the question since.
		$own += array_diff_key([PhotoConsent::KEY => true], array_flip(array_column($rest ?? $fields, 'key')));
		$keys += $own;
		$n = 0;
		foreach ($event->getStatus() === Event::STATUS_ARCHIVED ? [] : $this->registrations->findForEvent($event->getId()) as $r) {
			$data = json_decode((string)$r->getData(), true);
			$found = is_array($data) ? array_intersect_key($data, $own) : [];
			if ($found === [] || $r->getPhotoConsent() !== null) {
				continue;
			}
			$key = array_key_first($found);
			$text = is_scalar($found[$key]) ? (string)$found[$key] : '';
			ConsentService::setOldAnswer($r, ['text' => $text, 'answer' => PhotoConsent::answer($text, $own[$key])], $r->getCreatedAt());
			$r->setData((string)json_encode((object)array_diff_key($data, $own), JSON_UNESCAPED_UNICODE));
			// updated_at stays: nothing changed for the family, so the website needs no news.
			$this->registrations->update($r);
			$n++;
		}
		if ($rest === null) {
			return [0, $n];
		}
		$event->setRegFields((string)json_encode($rest, JSON_UNESCAPED_UNICODE));
		$this->events->update($event);
		return [1, $n];
	}

	/**
	 * @param array<string, bool> $keys gets the removed keys, and whether "only internal" was a choice
	 * @return ?list<array> the other fields; null if there is no question for photos
	 */
	private static function without(array $fields, array &$keys): ?array {
		$rest = [];
		foreach ($fields as $f) {
			if (PhotoConsent::isField($f)) {
				$keys[(string)$f['key']] = PhotoConsent::hasInternal((array)($f['options'] ?? []));
			} else {
				$rest[] = $f;
			}
		}
		return count($rest) === count($fields) ? null : $rest;
	}

	private function config(string $key): string {
		return $this->appConfig->getValueString(Application::APP_ID, $key, '');
	}

	private function save(string $key, mixed $value): void {
		$this->appConfig->setValueString(Application::APP_ID, $key, (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}
}
