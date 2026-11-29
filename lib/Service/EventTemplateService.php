<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCP\IL10N;

/**
 * Statische Veranstaltungs-Templates: Standardwerte + Registrierungsfelder
 * (zusätzlich zum Kernblock Kind/Sorgeberechtigte) je Veranstaltungstyp.
 */
class EventTemplateService {
	public function __construct(
		private ?IL10N $l10n = null,
	) {
	}

	/** Zusatzfelder für Übernachtungs-Freizeiten (Kinder/Jugendliche). */
	private function overnightFields(bool $zeltlager = false): array {
		$fields = [
			['key' => 'allergies', 'label' => 'Allergien / Unverträglichkeiten', 'type' => 'text', 'required' => false],
			['key' => 'medication', 'label' => 'Medikamente (Dauer-/Notfall)', 'type' => 'text', 'required' => false],
			['key' => 'health_notes', 'label' => 'Gesundheitliche Hinweise', 'type' => 'text', 'required' => false],
			['key' => 'swim', 'label' => 'Schwimmabzeichen', 'type' => 'select', 'required' => true,
				'options' => ['keins', 'Seepferdchen', 'Bronze', 'Silber', 'Gold']],
			['key' => 'dietary', 'label' => 'Essen', 'type' => 'select', 'required' => true,
				'options' => ['alles', 'vegetarisch', 'vegan', 'kein Schweinefleisch']],
			['key' => 'photo_consent', 'label' => 'Fotoerlaubnis', 'type' => 'select', 'required' => true,
				'options' => ['ja', 'nein', 'nur intern']],
			['key' => 'pickup_person', 'label' => 'Abholberechtigte Person(en)', 'type' => 'text', 'required' => true],
			['key' => 'comments', 'label' => 'Bemerkungen', 'type' => 'text', 'required' => false],
		];
		if ($zeltlager) {
			array_splice($fields, 6, 0, [
				['key' => 'tent_wish', 'label' => 'Zeltwunsch (mit wem?)', 'type' => 'text', 'required' => false],
			]);
		}
		return $fields;
	}

	/** Zusatzfelder für Tagesaktionen ohne Übernachtung. */
	private function dayFields(): array {
		return [
			['key' => 'dietary', 'label' => 'Essen', 'type' => 'select', 'required' => true,
				'options' => ['alles', 'vegetarisch', 'vegan', 'kein Schweinefleisch']],
			['key' => 'photo_consent', 'label' => 'Fotoerlaubnis', 'type' => 'select', 'required' => true,
				'options' => ['ja', 'nein', 'nur intern']],
			['key' => 'comments', 'label' => 'Bemerkungen', 'type' => 'text', 'required' => false],
		];
	}

	/** @return array<string,array> template id => definition */
	private function templates(): array {
		return [
			'ferienfreizeit_kids' => [
				'label' => 'Ferienfreizeit (Kinder)',
				'audience' => 'kids',
				'duration_days' => 7,
				'title_suggestion' => 'Ferienfreizeit Kinder %Y',
				'capacity' => 30,
				'reg_fields' => $this->overnightFields(),
			],
			'ferienfreizeit_youth' => [
				'label' => 'Ferienfreizeit (Jugendliche)',
				'audience' => 'youth',
				'duration_days' => 7,
				'title_suggestion' => 'Ferienfreizeit Jugend %Y',
				'capacity' => 25,
				'reg_fields' => $this->overnightFields(),
			],
			'zeltlager' => [
				'label' => 'Jugendzeltlager',
				'audience' => 'both',
				'duration_days' => 13,
				'title_suggestion' => 'Jugendzeltlager %Y',
				'capacity' => 60,
				'reg_fields' => $this->overnightFields(true),
			],
			'kinderwochenende' => [
				'label' => 'Kinderwochenende',
				'audience' => 'kids',
				'duration_days' => 2,
				'title_suggestion' => 'Kinderwochenende %Y',
				'capacity' => 20,
				'reg_fields' => $this->overnightFields(),
			],
			'monatsaktion' => [
				'label' => 'Monatsaktion',
				'audience' => 'kids',
				'duration_days' => 0,
				'title_suggestion' => 'Monatsaktion %m/%Y',
				'capacity' => 15,
				'reg_fields' => $this->dayFields(),
			],
			'custom' => [
				'label' => 'Leer / Eigenes',
				'audience' => null,
				'duration_days' => null,
				'title_suggestion' => null,
				'capacity' => null,
				'reg_fields' => [],
			],
		];
	}

	/** @return array[] serializable template list for the API */
	public function list(): array {
		$out = [];
		foreach ($this->templates() as $id => $t) {
			$out[] = [
				'id' => $id,
				'label' => $this->l10n?->t($t['label']) ?? $t['label'],
				'audience' => $t['audience'],
				'duration_days' => $t['duration_days'],
				'title_suggestion' => $t['title_suggestion'],
				'capacity' => $t['capacity'],
				'reg_fields' => $t['reg_fields'],
			];
		}
		return $out;
	}

	public function get(string $id): ?array {
		$t = $this->templates()[$id] ?? null;
		if ($t === null) {
			return null;
		}
		return ['id' => $id] + $t;
	}

	/**
	 * Template-Defaults auf ein neues Event anwenden (nur ungesetzte Felder).
	 * @param array $provided already-set field keys
	 */
	public function applyTo(\OCA\LeiterrundeVeranstaltungen\Db\Event $event, string $templateId, array $provided, string $startDate): void {
		$t = $this->get($templateId);
		if ($t === null) {
			return;
		}
		$event->setEventType($templateId);
		$event->setAudience($t['audience']);
		if (!isset($provided['title']) && $t['title_suggestion'] !== null) {
			$event->setTitle(strtr($t['title_suggestion'], [
				'%Y' => substr($startDate, 0, 4),
				'%m' => substr($startDate, 5, 2),
			]));
		}
		if (!isset($provided['end_date']) && $t['duration_days'] !== null && $t['duration_days'] > 0) {
			$start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
			if ($start !== false) {
				$event->setEndDate($start->modify('+' . $t['duration_days'] . ' days')->format('Y-m-d'));
			}
		}
		if (!isset($provided['capacity']) && $t['capacity'] !== null) {
			$event->setCapacity($t['capacity']);
		}
		if (!isset($provided['reg_fields'])) {
			$event->setRegFields((string)json_encode($t['reg_fields'], JSON_UNESCAPED_UNICODE));
		}
	}
}
