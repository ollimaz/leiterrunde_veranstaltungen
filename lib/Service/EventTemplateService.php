<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCP\IL10N;

/**
 * Veranstaltungs-Vorlagen: eingebaute Defaults plus instanzweit
 * konfigurierbare Vorlagen aus der App-Konfiguration.
 */
class EventTemplateService {
	private const CONFIG_KEY = 'event_templates';
	private const FIELD_SETS_KEY = 'event_reg_field_sets';
	private const MILESTONE_SETS_KEY = 'event_milestone_sets';
	private const KINDS = ['deadline', 'subsidy', 'milestone'];
	private const FIELD_TYPES = ['text', 'email', 'number', 'date', 'select'];

	public function __construct(
		private ModuleConfigService $config,
		private ?IL10N $l10n = null,
	) {
	}

	/** Zusatzfelder für Übernachtungs-Freizeiten (Kinder/Jugendliche). */
	private function overnightFields(): array {
		return [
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

	/** @return array<string,array> built-in registration field sets */
	private function baseRegFieldSets(): array {
		return [
			'overnight_core' => [
				'label' => 'Übernachtung (Standardfelder)',
				'fields' => $this->overnightFields(),
			],
			'day_core' => [
				'label' => 'Tagesaktion (Standardfelder)',
				'fields' => $this->dayFields(),
			],
		];
	}

	/** @return array<string,array> built-in timeline presets */
	private function baseMilestoneSets(): array {
		return [
			'freizeit_standard' => [
				'label' => 'Freizeit (Standardablauf)',
				'milestones' => [
					['label' => 'Zuschussantrag einreichen', 'kind' => 'subsidy', 'offset_days' => -90, 'amount' => null, 'notes' => null],
					['label' => 'Team vollständig besetzen', 'kind' => 'deadline', 'offset_days' => -21, 'amount' => null, 'notes' => null],
					['label' => 'Elternbrief versenden', 'kind' => 'milestone', 'offset_days' => -14, 'amount' => null, 'notes' => null],
				],
			],
		];
	}

	/** @return array<string,array> built-in template id => definition */
	private function baseTemplates(): array {
		return [
			'ferienfreizeit_kids' => [
				'label' => 'Ferienfreizeit (Kinder)',
				'audience' => 'kids',
				'duration_days' => 13,
				'title_suggestion' => 'Ferienfreizeit Kinder %Y',
				'capacity' => 30,
				'fee' => null,
				'reg_deadline_offset' => -28,
				'reg_fields_set' => 'overnight_core',
				'reg_fields' => [],
				'milestone_set' => 'freizeit_standard',
				'milestones' => [],
			],
			'ferienfreizeit_youth' => [
				'label' => 'Ferienfreizeit (Jugendliche)',
				'audience' => 'youth',
				'duration_days' => 13,
				'title_suggestion' => 'Ferienfreizeit Jugend %Y',
				'capacity' => 25,
				'fee' => null,
				'reg_deadline_offset' => -28,
				'reg_fields_set' => 'overnight_core',
				'reg_fields' => [],
				'milestone_set' => 'freizeit_standard',
				'milestones' => [],
			],
			'zeltlager' => [
				'label' => 'Zeltlager (Wochenende)',
				'audience' => 'both',
				'duration_days' => 2,
				'title_suggestion' => 'Zeltlager %Y',
				'capacity' => 60,
				'fee' => null,
				'reg_deadline_offset' => -21,
				'reg_fields_set' => 'overnight_core',
				'reg_fields' => [
					['key' => 'tent_wish', 'label' => 'Zeltwunsch (mit wem?)', 'type' => 'text', 'required' => false],
				],
				'milestone_set' => null,
				'milestones' => [
					['label' => 'Zuschussantrag einreichen', 'kind' => 'subsidy', 'offset_days' => -60, 'amount' => null, 'notes' => null],
					['label' => 'Zeltplatz reservieren', 'kind' => 'deadline', 'offset_days' => -42, 'amount' => null, 'notes' => null],
					['label' => 'Team vollständig besetzen', 'kind' => 'deadline', 'offset_days' => -14, 'amount' => null, 'notes' => null],
				],
			],
			'kinderwochenende' => [
				'label' => 'Kinderwochenende',
				'audience' => 'kids',
				'duration_days' => 2,
				'title_suggestion' => 'Kinderwochenende %Y',
				'capacity' => 20,
				'fee' => null,
				'reg_deadline_offset' => -14,
				'reg_fields_set' => 'overnight_core',
				'reg_fields' => [],
				'milestone_set' => null,
				'milestones' => [
					['label' => 'Haus buchen', 'kind' => 'deadline', 'offset_days' => -35, 'amount' => null, 'notes' => null],
					['label' => 'Team vollständig besetzen', 'kind' => 'deadline', 'offset_days' => -10, 'amount' => null, 'notes' => null],
				],
			],
			'monatsaktion' => [
				'label' => 'Monatsaktion',
				'audience' => 'kids',
				'duration_days' => 0,
				'title_suggestion' => 'Monatsaktion %m/%Y',
				'capacity' => 15,
				'fee' => null,
				'reg_deadline_offset' => -7,
				'reg_fields_set' => 'day_core',
				'reg_fields' => [],
				'milestone_set' => null,
				'milestones' => [
					['label' => 'Programm finalisieren', 'kind' => 'deadline', 'offset_days' => -7, 'amount' => null, 'notes' => null],
				],
			],
			'custom' => [
				'label' => 'Leer / Eigenes',
				'audience' => null,
				'duration_days' => null,
				'title_suggestion' => null,
				'capacity' => null,
				'fee' => null,
				'reg_deadline_offset' => null,
				'reg_fields_set' => null,
				'reg_fields' => [],
				'milestone_set' => null,
				'milestones' => [],
			],
		];
	}

	/** @return array<string,array> stored custom definitions and overrides */
	private function readStoredDefinitions(string $key, callable $normalizer): array {
		$raw = $this->config->get($key, '{}');
		try {
			$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $id => $definition) {
			if (!is_string($id) || !is_array($definition)) {
				continue;
			}
			try {
				$out[$id] = $normalizer($id, $definition);
			} catch (ApiException) {
				// Ein defekter Konfigurationseintrag darf die Veranstaltungsliste nicht lahmlegen.
			}
		}
		return $out;
	}

	private function writeStoredDefinitions(string $key, array $stored): void {
		$this->config->set($key, (string)json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	private function storedTemplates(): array {
		return $this->readStoredDefinitions(self::CONFIG_KEY, fn (string $id, array $definition) => $this->normalize($id, $definition, false));
	}

	private function writeStored(array $stored): void {
		$this->writeStoredDefinitions(self::CONFIG_KEY, $stored);
	}

	private function storedRegFieldSets(): array {
		return $this->readStoredDefinitions(self::FIELD_SETS_KEY, fn (string $id, array $definition) => $this->normalizeRegFieldSet($id, $definition));
	}

	private function writeStoredRegFieldSets(array $stored): void {
		$this->writeStoredDefinitions(self::FIELD_SETS_KEY, $stored);
	}

	private function storedMilestoneSets(): array {
		return $this->readStoredDefinitions(self::MILESTONE_SETS_KEY, fn (string $id, array $definition) => $this->normalizeMilestoneSet($id, $definition));
	}

	private function writeStoredMilestoneSets(array $stored): void {
		$this->writeStoredDefinitions(self::MILESTONE_SETS_KEY, $stored);
	}

	private static function stringValue(mixed $value, string $error): string {
		if ($value === null) {
			return '';
		}
		if (!is_scalar($value)) {
			throw new ApiException($error, 422);
		}
		return (string)$value;
	}

	private static function nullableInt(mixed $value, int $min, int $max, string $error): ?int {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_numeric($value) || (int)$value != $value || (int)$value < $min || (int)$value > $max) {
			throw new ApiException($error, 422);
		}
		return (int)$value;
	}

	private static function nullableMoney(mixed $value, string $error): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1000000) {
			throw new ApiException($error, 422);
		}
		return number_format((float)$value, 2, '.', '');
	}

	private static function nullableReference(mixed $value, string $error): ?string {
		$value = trim(self::stringValue($value, $error));
		if ($value === '') {
			return null;
		}
		if (!preg_match('/^[a-z0-9_]{1,40}$/', $value)) {
			throw new ApiException($error, 422);
		}
		return $value;
	}

	private static function decodeList(mixed $value, string $error): array {
		if ($value === null || $value === '') {
			return [];
		}
		if (is_string($value)) {
			try {
				$value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				throw new ApiException($error, 422);
			}
		}
		if (!is_array($value) || array_is_list($value) === false) {
			throw new ApiException($error, 422);
		}
		return $value;
	}

	private static function normalizeRegFields(mixed $value): array {
		$fields = self::decodeList($value, 'Invalid template registration fields');
		if (count($fields) > 50) {
			throw new ApiException('Too many template registration fields', 422);
		}
		$out = [];
		foreach ($fields as $field) {
			if (!is_array($field)) {
				throw new ApiException('Invalid template registration fields', 422);
			}
			$key = self::stringValue($field['key'] ?? '', 'Invalid template registration fields');
			$label = trim(self::stringValue($field['label'] ?? '', 'Invalid template registration fields'));
			$type = self::stringValue($field['type'] ?? '', 'Invalid template registration fields');
			if (!preg_match('/^[a-z0-9_]{1,50}$/', $key) || $label === '' || mb_strlen($label) > 200 || !in_array($type, self::FIELD_TYPES, true)) {
				throw new ApiException('Invalid template registration fields', 422);
			}
			$item = [
				'key' => $key,
				'label' => $label,
				'type' => $type,
				'required' => (bool)($field['required'] ?? false),
			];
			if ($type === 'select') {
				$options = $field['options'] ?? null;
				if (!is_array($options) || count($options) === 0 || count($options) > 50) {
					throw new ApiException('Invalid template registration fields', 422);
				}
				$item['options'] = [];
				foreach (array_values($options) as $option) {
					$option = trim(self::stringValue($option, 'Invalid template registration fields'));
					if ($option === '') {
						throw new ApiException('Invalid template registration fields', 422);
					}
					$item['options'][] = mb_substr($option, 0, 200);
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	private static function normalizeMilestones(mixed $value): array {
		$milestones = self::decodeList($value, 'Invalid template milestones');
		if (count($milestones) > 50) {
			throw new ApiException('Too many template milestones', 422);
		}
		$out = [];
		foreach ($milestones as $milestone) {
			if (!is_array($milestone)) {
				throw new ApiException('Invalid template milestones', 422);
			}
			$label = trim(self::stringValue($milestone['label'] ?? '', 'Invalid template milestones'));
			$kind = self::stringValue($milestone['kind'] ?? 'deadline', 'Invalid template milestones');
			$offset = self::nullableInt($milestone['offset_days'] ?? null, -365, 365, 'Invalid template milestone offset');
			if ($label === '' || mb_strlen($label) > 200 || !in_array($kind, self::KINDS, true) || $offset === null) {
				throw new ApiException('Invalid template milestones', 422);
			}
			$notes = trim(self::stringValue($milestone['notes'] ?? '', 'Template milestone notes too long'));
			if (mb_strlen($notes) > 1000) {
				throw new ApiException('Template milestone notes too long', 422);
			}
			$out[] = [
				'label' => $label,
				'kind' => $kind,
				'offset_days' => $offset,
				'amount' => $kind === 'subsidy' ? self::nullableMoney($milestone['amount'] ?? null, 'Invalid template milestone amount') : null,
				'notes' => $notes === '' ? null : $notes,
			];
		}
		return $out;
	}

	private static function normalizeSetLabel(mixed $value, string $error): string {
		$label = trim(self::stringValue($value, $error));
		if ($label === '' || mb_strlen($label) > 100) {
			throw new ApiException($error, 422);
		}
		return $label;
	}

	private static function validateSetId(string $id, string $error): void {
		if (!preg_match('/^[a-z0-9_]{1,40}$/', $id)) {
			throw new ApiException($error, 422);
		}
	}

	public function normalizeRegFieldSet(string $id, array $input): array {
		self::validateSetId($id, 'Invalid registration field set id');
		return [
			'label' => self::normalizeSetLabel($input['label'] ?? '', 'Invalid registration field set label'),
			'fields' => self::normalizeRegFields($input['fields'] ?? []),
		];
	}

	public function normalizeMilestoneSet(string $id, array $input): array {
		self::validateSetId($id, 'Invalid timeline preset id');
		return [
			'label' => self::normalizeSetLabel($input['label'] ?? '', 'Invalid timeline preset label'),
			'milestones' => self::normalizeMilestones($input['milestones'] ?? []),
		];
	}

	/** Validate and normalize a complete template definition. */
	public function normalize(string $id, array $input, bool $validateReferences = true): array {
		if (!preg_match('/^[a-z0-9_]{1,40}$/', $id)) {
			throw new ApiException('Invalid template id', 422);
		}
		$label = trim(self::stringValue($input['label'] ?? '', 'Invalid template label'));
		if ($label === '' || mb_strlen($label) > 100) {
			throw new ApiException('Invalid template label', 422);
		}
		$audience = self::stringValue($input['audience'] ?? null, 'Invalid audience');
		if ($audience === '') {
			$audience = null;
		}
		if ($audience !== null && !in_array($audience, ['kids', 'youth', 'both'], true)) {
			throw new ApiException('Invalid audience', 422);
		}
		$titleSuggestion = trim(self::stringValue($input['title_suggestion'] ?? '', 'Invalid template title suggestion'));
		if (mb_strlen($titleSuggestion) > 200) {
			throw new ApiException('Invalid template title suggestion', 422);
		}
		$regFieldsSet = self::nullableReference($input['reg_fields_set'] ?? null, 'Invalid registration field set');
		$milestoneSet = self::nullableReference($input['milestone_set'] ?? null, 'Invalid timeline preset');
		if ($validateReferences && $regFieldsSet !== null && $this->getRegFieldSet($regFieldsSet) === null) {
			throw new ApiException('Unknown registration field set', 422);
		}
		if ($validateReferences && $milestoneSet !== null && $this->getMilestoneSet($milestoneSet) === null) {
			throw new ApiException('Unknown timeline preset', 422);
		}
		$visibility = self::stringValue($input['web_visibility'] ?? null, 'Invalid visibility') ?: Event::WEB_LIST;
		if (!in_array($visibility, [Event::WEB_LIST, Event::WEB_TAG, Event::WEB_OFF], true)) {
			throw new ApiException('Invalid visibility', 422);
		}
		$tags = WebTags::normalize(self::stringValue($input['web_tags'] ?? null, 'A tag has at most 40 letters, digits, spaces and hyphens'));
		if ($visibility === Event::WEB_TAG && $tags === null) {
			throw new ApiException('Please enter at least one tag', 422);
		}
		return [
			'label' => $label,
			'audience' => $audience,
			'duration_days' => self::nullableInt($input['duration_days'] ?? null, 0, 60, 'Invalid template duration'),
			'title_suggestion' => $titleSuggestion === '' ? null : $titleSuggestion,
			'capacity' => self::nullableInt($input['capacity'] ?? null, 1, 10000, 'Invalid template capacity'),
			'fee' => self::nullableMoney($input['fee'] ?? null, 'Invalid template fee'),
			'bank_account_id' => self::nullableInt($input['bank_account_id'] ?? null, 1, PHP_INT_MAX, 'Invalid bank account'),
			'contact_email' => MailText::email(self::stringValue($input['contact_email'] ?? '', 'Please enter a valid email address')),
			'mail_template_id' => self::nullableInt($input['mail_template_id'] ?? null, 1, PHP_INT_MAX, 'Invalid template'),
			'web_visibility' => $visibility,
			'web_tags' => $tags,
			'reg_deadline_offset' => self::nullableInt($input['reg_deadline_offset'] ?? null, -365, 365, 'Invalid registration deadline offset'),
			'reg_fields_set' => $regFieldsSet,
			'reg_fields' => self::normalizeRegFields($input['reg_fields'] ?? []),
			'milestone_set' => $milestoneSet,
			'milestones' => self::normalizeMilestones($input['milestones'] ?? []),
			'day_plan' => ScheduleService::normalizePlan($input['day_plan'] ?? null),
		];
	}

	private static function mergeRegFields(array $shared, array $additional): array {
		$merged = [];
		foreach (array_merge($shared, $additional) as $field) {
			if (isset($field['key'])) {
				$merged[(string)$field['key']] = $field;
			}
		}
		return array_values($merged);
	}

	/** Resolve shared sets into the effective template while retaining the template's own entries. */
	private function resolveTemplate(array $template): array {
		$template['day_plan'] ??= [];
		$template['own_reg_fields'] = $template['reg_fields'];
		$template['own_milestones'] = $template['milestones'];
		if (($template['reg_fields_set'] ?? null) !== null) {
			$set = $this->getRegFieldSet((string)$template['reg_fields_set']);
			if ($set !== null) {
				$template['reg_fields'] = self::mergeRegFields($set['fields'], $template['reg_fields']);
			}
		}
		if (($template['milestone_set'] ?? null) !== null) {
			$set = $this->getMilestoneSet((string)$template['milestone_set']);
			if ($set !== null) {
				$template['milestones'] = array_merge($set['milestones'], $template['milestones']);
			}
		}
		return $template;
	}

	/** @return array[] serializable template list for the API */
	public function list(): array {
		$base = $this->baseTemplates();
		$stored = $this->storedTemplates();
		$out = [];
		foreach ($base as $id => $template) {
			$effective = $this->resolveTemplate($stored[$id] ?? $template);
			$effective['id'] = $id;
			$effective['label'] = $this->l10n?->t($effective['label']) ?? $effective['label'];
			$effective['builtin'] = true;
			$effective['customized'] = isset($stored[$id]);
			$out[] = $effective;
		}
		foreach ($stored as $id => $template) {
			if (isset($base[$id])) {
				continue;
			}
			$effective = $this->resolveTemplate($template);
			$effective['id'] = $id;
			$effective['builtin'] = false;
			$effective['customized'] = true;
			$out[] = $effective;
		}
		return $out;
	}

	public function get(string $id): ?array {
		foreach ($this->list() as $template) {
			if ($template['id'] === $id) {
				return $template;
			}
		}
		return null;
	}

	/** @return array[] serializable shared registration field sets */
	public function listRegFieldSets(): array {
		return $this->listSets($this->baseRegFieldSets(), $this->storedRegFieldSets(), 'fields');
	}

	public function getRegFieldSet(string $id): ?array {
		foreach ($this->listRegFieldSets() as $set) {
			if ($set['id'] === $id) {
				return $set;
			}
		}
		return null;
	}

	/** @return array[] serializable shared timeline presets */
	public function listMilestoneSets(): array {
		return $this->listSets($this->baseMilestoneSets(), $this->storedMilestoneSets(), 'milestones');
	}

	public function getMilestoneSet(string $id): ?array {
		foreach ($this->listMilestoneSets() as $set) {
			if ($set['id'] === $id) {
				return $set;
			}
		}
		return null;
	}

	private function listSets(array $base, array $stored, string $itemsKey): array {
		$out = [];
		foreach ($base as $id => $set) {
			$effective = $stored[$id] ?? $set;
			$out[] = [
				'id' => $id,
				'label' => $this->l10n?->t($effective['label']) ?? $effective['label'],
				$itemsKey => $effective[$itemsKey],
				'builtin' => true,
				'customized' => isset($stored[$id]),
			];
		}
		foreach ($stored as $id => $set) {
			if (isset($base[$id])) {
				continue;
			}
			$out[] = ['id' => $id, 'builtin' => false, 'customized' => true] + $set;
		}
		return $out;
	}

	private static function idBase(string $label, string $fallback): string {
		$label = strtr(mb_strtolower($label), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
		$base = (string)preg_replace('/[^a-z0-9]+/', '_', $label);
		$base = trim($base, '_');
		if ($base === '') {
			$base = $fallback;
		}
		return substr($base, 0, 34);
	}

	private static function uniqueId(string $base, array $existing): string {
		$id = $base;
		$i = 2;
		while (in_array($id, $existing, true)) {
			$id = $base . '_' . $i;
			$i++;
		}
		return $id;
	}

	public function suggestId(string $label): string {
		return self::uniqueId(self::idBase($label, 'template'), array_column($this->list(), 'id'));
	}

	public function suggestRegFieldSetId(string $label): string {
		return self::uniqueId(self::idBase($label, 'field_set'), array_column($this->listRegFieldSets(), 'id'));
	}

	public function suggestMilestoneSetId(string $label): string {
		return self::uniqueId(self::idBase($label, 'milestone_set'), array_column($this->listMilestoneSets(), 'id'));
	}

	public function save(string $id, array $input): array {
		$normalized = $this->normalize($id, $input);
		$stored = $this->storedTemplates();
		if (!isset($stored[$id]) && count($stored) >= 100) {
			throw new ApiException('Too many templates', 422);
		}
		$stored[$id] = $normalized;
		$this->writeStored($stored);
		return $this->get($id);
	}

	public function saveRegFieldSet(string $id, array $input): array {
		$normalized = $this->normalizeRegFieldSet($id, $input);
		$stored = $this->storedRegFieldSets();
		if (!isset($stored[$id]) && count($stored) >= 100) {
			throw new ApiException('Too many registration field sets', 422);
		}
		$stored[$id] = $normalized;
		$this->writeStoredRegFieldSets($stored);
		return $this->getRegFieldSet($id);
	}

	public function saveMilestoneSet(string $id, array $input): array {
		$normalized = $this->normalizeMilestoneSet($id, $input);
		$stored = $this->storedMilestoneSets();
		if (!isset($stored[$id]) && count($stored) >= 100) {
			throw new ApiException('Too many timeline presets', 422);
		}
		$stored[$id] = $normalized;
		$this->writeStoredMilestoneSets($stored);
		return $this->getMilestoneSet($id);
	}

	public function delete(string $id): void {
		$base = $this->baseTemplates();
		$stored = $this->storedTemplates();
		if (isset($stored[$id])) {
			unset($stored[$id]);
			$this->writeStored($stored);
			return;
		}
		if (isset($base[$id])) {
			throw new ApiException('Built-in templates cannot be deleted', 422);
		}
		throw new ApiException('Unknown template', 422);
	}

	private function regFieldSetInUse(string $id): bool {
		foreach ($this->list() as $template) {
			if (($template['reg_fields_set'] ?? null) === $id) {
				return true;
			}
		}
		return false;
	}

	private function milestoneSetInUse(string $id): bool {
		foreach ($this->list() as $template) {
			if (($template['milestone_set'] ?? null) === $id) {
				return true;
			}
		}
		return false;
	}

	public function deleteRegFieldSet(string $id): void {
		$base = $this->baseRegFieldSets();
		$stored = $this->storedRegFieldSets();
		if (isset($stored[$id])) {
			if (!isset($base[$id]) && $this->regFieldSetInUse($id)) {
				throw new ApiException('Registration field set is used by templates', 422);
			}
			unset($stored[$id]);
			$this->writeStoredRegFieldSets($stored);
			return;
		}
		if (isset($base[$id])) {
			throw new ApiException('Built-in registration field sets cannot be deleted', 422);
		}
		throw new ApiException('Unknown registration field set', 422);
	}

	public function deleteMilestoneSet(string $id): void {
		$base = $this->baseMilestoneSets();
		$stored = $this->storedMilestoneSets();
		if (isset($stored[$id])) {
			if (!isset($base[$id]) && $this->milestoneSetInUse($id)) {
				throw new ApiException('Timeline preset is used by templates', 422);
			}
			unset($stored[$id]);
			$this->writeStoredMilestoneSets($stored);
			return;
		}
		if (isset($base[$id])) {
			throw new ApiException('Built-in timeline presets cannot be deleted', 422);
		}
		throw new ApiException('Unknown timeline preset', 422);
	}

	/**
	 * Template-Defaults auf ein neues Event anwenden (nur ungesetzte Felder).
	 * @param array $provided already-set field keys
	 */
	public function applyTo(Event $event, string $templateId, array $provided, string $startDate): void {
		$t = $this->get($templateId);
		if ($t === null) {
			return;
		}
		$event->setEventType($templateId);
		$event->setAudience($t['audience']);
		$start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
		if (!isset($provided['title']) && $t['title_suggestion'] !== null) {
			$event->setTitle(strtr($t['title_suggestion'], [
				'%Y' => substr($startDate, 0, 4),
				'%m' => substr($startDate, 5, 2),
			]));
		}
		if ($start !== false && !isset($provided['end_date']) && $t['duration_days'] !== null) {
			$event->setEndDate($start->modify('+' . $t['duration_days'] . ' days')->format('Y-m-d'));
		}
		if ($start !== false && !isset($provided['reg_deadline']) && $t['reg_deadline_offset'] !== null) {
			$offset = (int)$t['reg_deadline_offset'];
			$event->setRegDeadline($start->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d'));
		}
		if (!isset($provided['capacity']) && $t['capacity'] !== null) {
			$event->setCapacity($t['capacity']);
		}
		if (!isset($provided['fee']) && $t['fee'] !== null) {
			$event->setFee($t['fee']);
		}
		if (!isset($provided['bank_account_id'])) {
			$event->setBankAccountId($t['bank_account_id'] ?? null);
		}
		if (!isset($provided['contact_email'])) {
			$event->setContactEmail($t['contact_email'] ?? null);
		}
		$event->setWebVisibility($t['web_visibility'] ?? Event::WEB_LIST);
		$event->setWebTags($t['web_tags'] ?? null);
		if (!isset($provided['reg_fields'])) {
			$event->setRegFields((string)json_encode($t['reg_fields'], JSON_UNESCAPED_UNICODE));
		}
	}
}
