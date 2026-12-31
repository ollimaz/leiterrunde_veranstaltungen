<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventDuty;
use OCA\LeiterrundeVeranstaltungen\Db\EventDutyMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntry;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;

/** The day plan: what happens when during the event, and who takes care of it. */
class ScheduleService {
	/** More days than any camp has, so that a wrong end date cannot create endless entries. */
	public const MAX_DAYS = 60;
	/** Everybody moves on by one each day: today's day leader has kitchen duty tomorrow, and so on. */
	public const DUTIES = ['leader', 'kitchen', 'cleaning', 'kiosk'];
	/** On which days of an event an entry of a normal day is needed. */
	private const TEMPLATE_DAYS = ['all', 'not_first', 'not_last', 'middle'];

	public function __construct(
		private ScheduleEntryMapper $mapper,
		private EventTeamMapper $team,
		private PersonMapper $persons,
		private EventDutyMapper $duties,
		private ?IL10N $l10n = null,
	) {
	}

	public function list(Event $event): array {
		$names = $this->teamNames((int)$event->getId());
		$onDuty = $this->onDuty($event, $names);
		return array_map(fn ($e) => $this->present($e, $names, $onDuty), $this->mapper->findForEvent((int)$event->getId()));
	}

	/** One entry for each of the given days, for example a duty that comes back every day. */
	public function create(Event $event, array $input): array {
		$dates = $input['dates'] ?? null;
		if (!is_array($dates) || $dates === [] || count($dates) > self::MAX_DAYS) {
			throw new ApiException('Choose at least one day', 422);
		}
		$names = $this->teamNames((int)$event->getId());
		$data = self::validate($input, $names);
		$days = [];
		foreach ($dates as $date) {
			$days[] = self::day($event, $date);
		}
		$onDuty = $this->onDuty($event, $names);
		$out = [];
		foreach (array_unique($days) as $day) {
			$entry = new ScheduleEntry();
			$entry->setEventId((int)$event->getId());
			$entry->setDay($day);
			$this->fill($entry, $data);
			$entry->setCreatedAt(time());
			$out[] = $this->present($this->mapper->insert($entry), $names, $onDuty);
		}
		return $out;
	}

	/**
	 * With same_days, what changed also changes for the same entry on the other days:
	 * breakfast is later from now on, but everybody keeps their own people.
	 * @return array{0: array, 1: array} the entry before and after
	 */
	public function update(Event $event, int $id, array $input): array {
		$entry = $this->mapper->findInEvent($id, (int)$event->getId());
		$names = $this->teamNames((int)$event->getId());
		$onDuty = $this->onDuty($event, $names);
		$before = $this->present($entry, $names, $onDuty);
		$input += $before;
		$data = self::validate($input, $names);
		$twins = ($input['same_days'] ?? false) === true ? $this->twins($entry) : [];
		$old = self::data($entry);
		$changed = array_filter($data, static fn ($value, $key) => $value !== $old[$key], ARRAY_FILTER_USE_BOTH);
		// An entry that was left outside when the event got shorter can still be edited.
		if ($input['date'] !== $entry->getDay()) {
			$entry->setDay(self::day($event, $input['date']));
		}
		$this->fill($entry, $data);
		$after = $this->present($this->mapper->update($entry), $names, $onDuty);
		foreach ($changed === [] ? [] : $twins as $twin) {
			$this->fill($twin, $changed + self::data($twin));
			$this->mapper->update($twin);
		}
		return [$before, $after];
	}

	/** @return ScheduleEntry[] the same thing at the same time on other days */
	private function twins(ScheduleEntry $entry): array {
		$key = static fn (ScheduleEntry $e) => [$e->getTitle(), $e->getStartTime(), $e->getEndTime()];
		return array_values(array_filter($this->mapper->findForEvent($entry->getEventId()),
			static fn ($e) => $e->getId() !== $entry->getId() && $e->getDay() !== $entry->getDay() && $key($e) === $key($entry)));
	}

	/* ---- Normal day from a template ---- */

	/** Validate the normal day of an event template. */
	public static function normalizePlan(mixed $plan): array {
		if ($plan === null) {
			return [];
		}
		if (!is_array($plan) || !array_is_list($plan) || count($plan) > 50) {
			throw new ApiException('Invalid normal day', 422);
		}
		return array_map(static function ($item) {
			if (!is_array($item) || !in_array($item['days'] ?? 'all', self::TEMPLATE_DAYS, true)) {
				throw new ApiException('Invalid normal day', 422);
			}
			$data = self::validate(['person_ids' => []] + $item, []);
			unset($data['person_ids']);
			return $data + ['days' => $item['days'] ?? 'all'];
		}, $plan);
	}

	public function hasEntries(Event $event): bool {
		return $this->mapper->findForEvent((int)$event->getId()) !== [];
	}

	/**
	 * Fill days with the normal day. What is already there stays and does not come twice.
	 * @param list<mixed>|null $dates all days of the event if empty
	 * @param bool $countOnly only tell how many there would be
	 * @return int number of new entries
	 */
	public function applyPlan(Event $event, array $plan, ?array $dates = null, bool $countOnly = false): int {
		$first = $event->getStartDate();
		$last = $event->getEndDate() ?: $first;
		$days = $dates === null ? self::eventDays($event) : array_unique(array_map(static fn ($d) => self::day($event, $d), $dates));
		if ($days === [] || count($days) > self::MAX_DAYS) {
			throw new ApiException('Choose at least one day', 422);
		}
		$known = [];
		foreach ($this->mapper->findForEvent((int)$event->getId()) as $e) {
			$known[$e->getDay()][$e->getTitle() . "\n" . $e->getStartTime()] = true;
		}
		$count = 0;
		foreach ($days as $day) {
			foreach ($plan as $item) {
				if (($day === $first && in_array($item['days'], ['not_first', 'middle'], true))
					|| ($day === $last && in_array($item['days'], ['not_last', 'middle'], true))
					|| isset($known[$day][$item['title'] . "\n" . $item['start_time']])) {
					continue;
				}
				$count++;
				if ($countOnly) {
					continue;
				}
				$entry = new ScheduleEntry();
				$entry->setEventId((int)$event->getId());
				$entry->setDay($day);
				$this->fill($entry, $item + ['person_ids' => null]);
				$entry->setCreatedAt(time());
				$this->mapper->insert($entry);
			}
		}
		return $count;
	}

	/** @return string[] */
	private static function eventDays(Event $event): array {
		$day = new \DateTimeImmutable($event->getStartDate());
		$last = $event->getEndDate() ?: $event->getStartDate();
		$days = [];
		while ($day->format('Y-m-d') <= $last && count($days) < self::MAX_DAYS) {
			$days[] = $day->format('Y-m-d');
			$day = $day->modify('+1 day');
		}
		return $days;
	}

	/* ---- Duties of the day ---- */

	public function roster(Event $event): array {
		$out = [];
		foreach ($this->onDuty($event, $this->teamNames((int)$event->getId())) as $day => $duties) {
			foreach (self::DUTIES as $duty) {
				if (isset($duties[$duty])) {
					$out[] = ['date' => $day, 'duty' => $duty, 'duty_name' => $this->dutyName($duty)] + $duties[$duty];
				}
			}
		}
		return $out;
	}

	/** @param array<int, mixed> $rows [{date, duty, person_id}], they replace all duties of the event */
	public function saveRoster(Event $event, array $rows): array {
		$id = (int)$event->getId();
		$names = $this->teamNames($id);
		$stored = $this->duties->findForEvent($id);
		$oldDays = array_map(static fn (EventDuty $d) => $d->getDay(), $stored);
		$new = [];
		foreach ($rows as $row) {
			$person = is_array($row) ? ($row['person_id'] ?? null) : null;
			$duty = is_array($row) ? ($row['duty'] ?? null) : null;
			if (!is_int($person) || !isset($names[$person])) {
				throw new ApiException('Only people from the team can be responsible', 422);
			}
			if (!in_array($duty, self::DUTIES, true)) {
				throw new ApiException('Invalid duty', 422);
			}
			$date = $row['date'] ?? null;
			// Left over after the event got shorter: may stay, like the entries.
			$day = in_array($date, $oldDays, true) ? $date : self::day($event, $date);
			$d = new EventDuty();
			$d->setEventId($id);
			$d->setDay($day);
			$d->setDuty($duty);
			$d->setPersonId($person);
			$new[$day . $duty] = $d;
		}
		// Not on the screen while the kiosk is off, so they must not get lost.
		if (!$event->getKioskEnabled()) {
			foreach ($stored as $d) {
				if ($d->getDuty() === 'kiosk' && !isset($new[$d->getDay() . 'kiosk'])) {
					$copy = new EventDuty();
					$copy->setEventId($id);
					$copy->setDay($d->getDay());
					$copy->setDuty('kiosk');
					$copy->setPersonId($d->getPersonId());
					$new[$d->getDay() . 'kiosk'] = $copy;
				}
			}
		}
		$this->duties->replaceForEvent($id, array_values($new));
		return $this->roster($event);
	}

	/** @return array<string, array<string, array{person_id: int, person_name: string}>> day → duty → person */
	private function onDuty(Event $event, array $names): array {
		$out = [];
		foreach ($this->duties->findForEvent((int)$event->getId()) as $d) {
			if (isset($names[$d->getPersonId()]) && ($d->getDuty() !== 'kiosk' || $event->getKioskEnabled())) {
				$out[$d->getDay()][$d->getDuty()] = ['person_id' => $d->getPersonId(), 'person_name' => $names[$d->getPersonId()]];
			}
		}
		return $out;
	}

	private function dutyName(string $duty): string {
		$name = ['leader' => 'Day leader', 'kitchen' => 'Kitchen duty', 'cleaning' => 'Cleaning duty', 'kiosk' => 'Kiosk'][$duty];
		return $this->l10n?->t($name) ?? $name;
	}

	public function deleteForEvent(int $eventId): void {
		$this->mapper->deleteForEvent($eventId);
		$this->duties->deleteForEvent($eventId);
	}

	/** The plan stays, but not who was responsible. */
	public function forgetPersons(int $eventId): void {
		foreach ($this->mapper->findForEvent($eventId) as $entry) {
			$entry->setPersonIds(null);
			$this->mapper->update($entry);
		}
		$this->duties->deleteForEvent($eventId);
	}

	public function delete(Event $event, int $id): void {
		$this->mapper->delete($this->mapper->findInEvent($id, (int)$event->getId()));
	}

	/**
	 * If the whole event moves, the plan moves with it. If it only gets longer or
	 * shorter, every entry stays on its date.
	 */
	public function follow(Event $event, string $oldStart, ?string $oldEnd): void {
		$days = self::days($oldStart, $event->getStartDate());
		if ($days === 0 || $days !== self::days($oldEnd ?: $oldStart, $event->getEndDate() ?: $event->getStartDate())) {
			return;
		}
		$move = static fn (string $day) => (new \DateTimeImmutable($day))->modify(sprintf('%+d days', $days))->format('Y-m-d');
		foreach ($this->mapper->findForEvent((int)$event->getId()) as $entry) {
			$entry->setDay($move($entry->getDay()));
			$this->mapper->update($entry);
		}
		$moved = [];
		foreach ($this->duties->findForEvent((int)$event->getId()) as $old) {
			$d = new EventDuty();
			$d->setEventId($old->getEventId());
			$d->setDay($move($old->getDay()));
			$d->setDuty($old->getDuty());
			$d->setPersonId($old->getPersonId());
			$moved[] = $d;
		}
		if ($moved !== []) {
			$this->duties->replaceForEvent((int)$event->getId(), $moved);
		}
	}

	private static function days(string $from, string $to): int {
		return (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
	}

	/** responsible holds everybody: who has the duty on this day first, then the people of this entry. */
	private function present(ScheduleEntry $e, array $names, array $onDuty): array {
		$ids = array_values(array_filter($e->personIdList(), static fn (int $id) => isset($names[$id])));
		$duty = $e->getDuty();
		$responsible = isset($onDuty[$e->getDay()][$duty ?? '']) ? [$onDuty[$e->getDay()][$duty]] : [];
		foreach ($ids as $id) {
			if ($id !== ($responsible[0]['person_id'] ?? null)) {
				$responsible[] = ['person_id' => $id, 'person_name' => $names[$id]];
			}
		}
		return [
			'id' => $e->getId(),
			'event_id' => $e->getEventId(),
			'date' => $e->getDay(),
			'start_time' => $e->getStartTime(),
			'end_time' => $e->getEndTime(),
			'title' => $e->getTitle(),
			'description' => $e->getDescription(),
			'location' => $e->getLocation(),
			'group_name' => $e->getGroupName(),
			'duty' => $duty,
			'duty_name' => $duty === null ? null : $this->dutyName($duty),
			'person_ids' => $ids,
			'responsible' => $responsible,
		];
	}

	/** @return array<int, string> names of the people in the team of the event */
	private function teamNames(int $eventId): array {
		$names = [];
		foreach ($this->team->findForEvent($eventId) as $member) {
			try {
				$p = $this->persons->find($member->getPersonId());
				$names[$member->getPersonId()] = trim($p->getFirstName() . ' ' . $p->getLastName());
			} catch (DoesNotExistException) {
				// The person was deleted, but is still in the team list.
			}
		}
		return $names;
	}

	private static function day(Event $event, mixed $value): string {
		$date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
		if ($date === false || $date->format('Y-m-d') !== $value) {
			throw new ApiException('Invalid date: %s', 422, ['date']);
		}
		if ($value < $event->getStartDate() || $value > ($event->getEndDate() ?: $event->getStartDate())) {
			throw new ApiException('This day is not part of the event', 422);
		}
		return $value;
	}

	private static function validate(array $input, array $names): array {
		$title = self::text($input['title'] ?? null, 200);
		if ($title === null) {
			throw new ApiException('Please enter a title', 422);
		}
		$start = self::time($input['start_time'] ?? null);
		$end = self::time($input['end_time'] ?? null);
		if ($end !== null && $start === null) {
			throw new ApiException('An end time needs a start time', 422);
		}
		$duty = $input['duty'] ?? null;
		if ($duty !== null && !in_array($duty, self::DUTIES, true)) {
			throw new ApiException('Invalid duty', 422);
		}
		$ids = $input['person_ids'] ?? [];
		if (!is_array($ids)) {
			throw new ApiException('Only people from the team can be responsible', 422);
		}
		foreach ($ids as $id) {
			if (!is_int($id) || !isset($names[$id])) {
				throw new ApiException('Only people from the team can be responsible', 422);
			}
		}
		return [
			'title' => $title,
			'start_time' => $start,
			'end_time' => $end,
			'description' => self::text($input['description'] ?? null, 2000),
			'location' => self::text($input['location'] ?? null, 200),
			'group_name' => self::text($input['group_name'] ?? null, 200),
			'duty' => $duty,
			'person_ids' => $ids === [] ? null : (string)json_encode(array_values(array_unique($ids))),
		];
	}

	/** The entry in the form that validate() returns. */
	private static function data(ScheduleEntry $e): array {
		return [
			'title' => $e->getTitle(), 'start_time' => $e->getStartTime(), 'end_time' => $e->getEndTime(), 'description' => $e->getDescription(),
			'location' => $e->getLocation(), 'group_name' => $e->getGroupName(), 'duty' => $e->getDuty(), 'person_ids' => $e->getPersonIds(),
		];
	}

	private function fill(ScheduleEntry $entry, array $data): void {
		$entry->setTitle($data['title']);
		$entry->setStartTime($data['start_time']);
		$entry->setEndTime($data['end_time']);
		$entry->setDescription($data['description']);
		$entry->setLocation($data['location']);
		$entry->setGroupName($data['group_name']);
		$entry->setDuty($data['duty']);
		$entry->setPersonIds($data['person_ids']);
		$entry->setUpdatedAt(time());
	}

	private static function text(mixed $value, int $max): ?string {
		if ($value !== null && !is_string($value)) {
			throw new ApiException('Invalid text', 422);
		}
		$value = trim((string)$value);
		if (mb_strlen($value) > $max) {
			throw new ApiException('A text is too long (max %s characters)', 422, [$max]);
		}
		return $value === '' ? null : $value;
	}

	private static function time(mixed $value): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) !== 1) {
			throw new ApiException('Invalid time', 422);
		}
		return $value;
	}
}
