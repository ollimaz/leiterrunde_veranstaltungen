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
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntry;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;
use OCP\AppFramework\Db\DoesNotExistException;

/** The day plan: what happens when during the event, and who takes care of it. */
class ScheduleService {
	/** More days than any camp has, so that a wrong end date cannot create endless entries. */
	public const MAX_DAYS = 60;

	public function __construct(
		private ScheduleEntryMapper $mapper,
		private EventTeamMapper $team,
		private PersonMapper $persons,
	) {
	}

	public function list(Event $event): array {
		$names = $this->teamNames((int)$event->getId());
		return array_map(static fn ($e) => self::present($e, $names), $this->mapper->findForEvent((int)$event->getId()));
	}

	/** One entry for each of the given days, for example a duty that comes back every day. */
	public function create(Event $event, array $input): array {
		$dates = $input['dates'] ?? null;
		if (!is_array($dates) || $dates === [] || count($dates) > self::MAX_DAYS) {
			throw new ApiException('Choose at least one day', 422);
		}
		$names = $this->teamNames((int)$event->getId());
		$data = $this->validate($input, $names);
		$days = [];
		foreach ($dates as $date) {
			$days[] = self::day($event, $date);
		}
		$out = [];
		foreach (array_unique($days) as $day) {
			$entry = new ScheduleEntry();
			$entry->setEventId((int)$event->getId());
			$entry->setDay($day);
			$this->fill($entry, $data);
			$entry->setCreatedAt(time());
			$out[] = self::present($this->mapper->insert($entry), $names);
		}
		return $out;
	}

	/** @return array{0: array, 1: array} the entry before and after */
	public function update(Event $event, int $id, array $input): array {
		$entry = $this->mapper->findInEvent($id, (int)$event->getId());
		$names = $this->teamNames((int)$event->getId());
		$before = self::present($entry, $names);
		$input += $before + ['person_ids' => array_column($before['responsible'], 'person_id')];
		$data = $this->validate($input, $names);
		// An entry that was left outside when the event got shorter can still be edited.
		if ($input['date'] !== $entry->getDay()) {
			$entry->setDay(self::day($event, $input['date']));
		}
		$this->fill($entry, $data);
		return [$before, self::present($this->mapper->update($entry), $names)];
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
		foreach ($this->mapper->findForEvent((int)$event->getId()) as $entry) {
			$entry->setDay((new \DateTimeImmutable($entry->getDay()))->modify(sprintf('%+d days', $days))->format('Y-m-d'));
			$this->mapper->update($entry);
		}
	}

	private static function days(string $from, string $to): int {
		return (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
	}

	private static function present(ScheduleEntry $e, array $names): array {
		$responsible = [];
		foreach ($e->personIdList() as $id) {
			if (isset($names[$id])) {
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

	private function validate(array $input, array $names): array {
		$title = self::text($input['title'] ?? null, 200);
		if ($title === null) {
			throw new ApiException('Please enter a title', 422);
		}
		$start = self::time($input['start_time'] ?? null);
		$end = self::time($input['end_time'] ?? null);
		if ($end !== null && $start === null) {
			throw new ApiException('An end time needs a start time', 422);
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
			'person_ids' => $ids === [] ? null : (string)json_encode(array_values(array_unique($ids))),
		];
	}

	private function fill(ScheduleEntry $entry, array $data): void {
		$entry->setTitle($data['title']);
		$entry->setStartTime($data['start_time']);
		$entry->setEndTime($data['end_time']);
		$entry->setDescription($data['description']);
		$entry->setLocation($data['location']);
		$entry->setGroupName($data['group_name']);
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
