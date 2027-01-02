<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\DateRules;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\Leiterrunde\Service\Sync\Signer;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\Meetup;
use OCA\LeiterrundeVeranstaltungen\Db\MeetupMapper;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\SyncClient;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Regular meetups, for example a weekly group: no registration, families only see
 * when it takes place. The website always gets the whole list with the days of the
 * next year, so it does not have to know how they repeat.
 */
class MeetupService {
	private const PUSH = 'meetups_push';
	private const PUSHED_AT = 'meetups_pushed_at';
	private const AHEAD_DAYS = 400;
	/** The website knows the days of about a year. Long before it runs out of them, it gets new ones. */
	private const REFRESH = 30 * 86400;
	private const MAX_BREAKS = 60;

	public function __construct(
		private MeetupMapper $mapper,
		private LocationService $locations,
		private ModuleConfigService $config,
		private SettingsService $settings,
		private IClientService $clients,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{meetups: array[], website: string} */
	public function overview(string $today): array {
		return [
			'meetups' => array_map(static fn (Meetup $m) => self::row($m, $today), $this->mapper->findAll()),
			// '' all is well, else what the last attempt said: open, off, old, error
			'website' => $this->config->get(self::PUSH),
		];
	}

	public static function row(Meetup $m, string $today): array {
		return ['breaks' => $m->breakList(), 'next' => array_slice(self::days($m, $today), 0, 5)] + $m->jsonSerialize();
	}

	/** @return string[] the days on which it takes place */
	public static function days(Meetup $m, string $today): array {
		$days = DateRules::days($m->getStartDate(), $m->getFreq(), $m->getRepeatUntil(), $today, DateRules::plus($today, self::AHEAD_DAYS));
		$breaks = $m->breakList();
		return array_values(array_filter($days, static function (string $day) use ($breaks) {
			foreach ($breaks as $b) {
				if ($day >= $b['from'] && $day <= $b['to']) {
					return false;
				}
			}
			return true;
		}));
	}

	/** @return array{0: ?array, 1: Meetup} before and after */
	public function save(?int $id, array $in): array {
		$m = $id === null ? new Meetup() : $this->mapper->find($id);
		$before = $id === null ? null : $m->jsonSerialize();
		$this->fill($m, $in);
		$m->setUpdatedAt(time());
		if ($id === null) {
			$m->setCreatedAt(time());
		}
		$shown = $m->getOnWebsite() === 1 || ($before['on_website'] ?? 0) === 1;
		$m = $id === null ? $this->mapper->insert($m) : $this->mapper->update($m);
		if ($shown) {
			$this->config->set(self::PUSH, 'open');
		}
		return [$before, $m];
	}

	public function delete(int $id): void {
		$m = $this->mapper->find($id);
		$this->mapper->delete($m);
		if ($m->getOnWebsite() === 1) {
			$this->config->set(self::PUSH, 'open');
		}
	}

	private static function dayOrNull(mixed $v): ?string {
		if ($v === null || $v === '') {
			return null;
		}
		$day = DateRules::day($v)?->format('Y-m-d');
		if ($day === null || $day < '2000-01-01' || $day > '2100-12-31') {
			throw new ApiException('Please enter a valid day', 422);
		}
		return $day;
	}

	private static function timeOrNull(mixed $v): ?string {
		if ($v === null || $v === '') {
			return null;
		}
		if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v)) {
			throw new ApiException('Please enter a valid time', 422);
		}
		return $v;
	}

	private static function ageOrNull(mixed $v): ?int {
		if ($v === null || $v === '') {
			return null;
		}
		$age = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 99]]);
		if ($age === false) {
			throw new ApiException('Please enter a valid age', 422);
		}
		return $age;
	}

	private function fill(Meetup $m, array $in): void {
		$m->setTitle(LocationService::text($in['title'] ?? null, 200) ?? throw new ApiException('Please enter a title', 422));
		$m->setDescription(LocationService::text($in['description'] ?? null, 5000, true));
		$start = self::dayOrNull($in['start_date'] ?? null) ?? throw new ApiException('Please enter a valid day', 422);
		$until = self::dayOrNull($in['repeat_until'] ?? null);
		$freq = (string)($in['freq'] ?? '');
		if (!in_array($freq, DateRules::FREQS, true) || $freq === 'once') {
			throw new ApiException('Please choose how it repeats', 422);
		}
		$from = self::timeOrNull($in['start_time'] ?? null);
		$to = $from === null ? null : self::timeOrNull($in['end_time'] ?? null);
		$ageMin = self::ageOrNull($in['age_min'] ?? null);
		$ageMax = self::ageOrNull($in['age_max'] ?? null);
		if (($until !== null && $until < $start) || ($from !== null && $from === $to)) {
			throw new ApiException('The end is before the start', 422);
		}
		if ($ageMin !== null && $ageMax !== null && $ageMin > $ageMax) {
			throw new ApiException('Please enter a valid age', 422);
		}
		$m->setStartDate($start);
		$m->setRepeatUntil($until);
		$m->setFreq($freq);
		$m->setStartTime($from);
		$m->setEndTime($to);
		$m->setAgeMin($ageMin);
		$m->setAgeMax($ageMax);
		$m->setContact(LocationService::text($in['contact'] ?? null, 200));
		$m->setOnWebsite(!empty($in['on_website']) ? 1 : 0);

		$breaks = [];
		foreach (is_array($in['breaks'] ?? null) ? $in['breaks'] : [] as $b) {
			$first = self::dayOrNull($b['from'] ?? null);
			$last = self::dayOrNull($b['to'] ?? null) ?? $first;
			if ($first === null) {
				if ($last === null) {
					continue;
				}
				$first = $last;
			}
			if ($last < $first) {
				throw new ApiException('The end is before the start', 422);
			}
			$breaks[] = ['from' => $first, 'to' => $last, 'note' => (string)LocationService::text($b['note'] ?? null, 100)];
		}
		if (count($breaks) > self::MAX_BREAKS) {
			throw new ApiException('Please delete some of the old breaks', 422);
		}
		usort($breaks, static fn ($a, $b) => $a['from'] <=> $b['from']);
		$m->setBreaks($breaks === [] ? null : (string)json_encode($breaks, JSON_UNESCAPED_UNICODE));

		// The saved locations work with events; this one is only needed for them.
		$place = self::place($m);
		$data = $this->locations->connect($place, array_intersect_key($in, array_flip(['location', 'location_id', 'new_location'])));
		if (array_key_exists('location', $data)) {
			$m->setLocation(LocationService::text($data['location'], 255));
		}
		$m->setLocationId($m->getLocation() === null ? null : $place->getLocationId());
	}

	private static function place(Meetup $m): Event {
		$e = new Event();
		$e->setLocation($m->getLocation());
		$e->setLocationId($m->getLocationId());
		return $e;
	}

	/** What the website gets: only what it shows, and only the ones it may show. @return array[] */
	public function forWebsite(string $today): array {
		$out = [];
		foreach ($this->mapper->findAll() as $m) {
			if ($m->getOnWebsite() !== 1 || ($m->getRepeatUntil() !== null && $m->getRepeatUntil() < $today)) {
				continue;
			}
			$out[] = [
				'id' => $m->getId(),
				'title' => $m->getTitle(),
				'description' => (string)$m->getDescription(),
				'freq' => $m->getFreq(),
				'start_date' => $m->getStartDate(),
				'start_time' => (string)$m->getStartTime(),
				'end_time' => (string)$m->getEndTime(),
				'dates' => self::days($m, $today),
				'breaks' => array_values(array_filter($m->breakList(), static fn ($b) => $b['to'] >= $today)),
				'location' => (string)$m->getLocation(),
				'place' => $this->locations->forWebsite(self::place($m)),
				'age_min' => $m->getAgeMin(),
				'age_max' => $m->getAgeMax(),
				'contact' => (string)$m->getContact(),
			];
		}
		return $out;
	}

	/**
	 * Sends the list. Never throws; SyncRetryJob repeats it until the website has it.
	 * @return string '' sent, 'off' (no website), 'old' (plugin before 3.24.0) or 'error'
	 */
	public function push(string $today): string {
		$url = rtrim($this->config->get('remote_url'), '/');
		$secret = $this->settings->get('shared_secret');
		$state = 'off';
		if ($url !== '' && $secret !== '') {
			try {
				$res = (new SyncClient($this->clients, new Signer($secret)))->post(
					$url . '/wp-json/leiterrunde-anmeldung/v1/event',
					(string)json_encode(['meetups' => $this->forWebsite($today)], JSON_UNESCAPED_SLASHES),
					10
				);
				$data = json_decode($res['body'], true);
				$state = $res['code'] === 200 && ($data['meetups'] ?? null) === true ? '' : ($res['code'] === 422 ? 'old' : 'error');
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde Sync (meetups): ' . $e->getMessage());
				$state = (int)$e->getCode() === 422 ? 'old' : 'error'; // the HTTP client throws on 4xx and 5xx
			}
		}
		$this->config->set(self::PUSH, $state);
		if ($state === '') {
			$this->config->set(self::PUSHED_AT, (string)time());
		}
		return $state;
	}

	/** Called by the background job: sends what is open, and new days from time to time. */
	public function pushIfNeeded(string $today): void {
		$at = (int)$this->config->get(self::PUSHED_AT, '0');
		if ($this->config->get(self::PUSH) !== '' || ($at !== 0 && $at < time() - self::REFRESH)) {
			$this->push($today);
		}
	}

	/** A saved location has changed: its address may be on the website with a meetup. */
	public function locationChanged(int $locationId): void {
		foreach ($this->mapper->findAll() as $m) {
			if ($m->getLocationId() === $locationId && $m->getOnWebsite() === 1) {
				$this->config->set(self::PUSH, 'open');
				return;
			}
		}
	}

	/** Two locations were merged into one. */
	public function locationMerged(int $from, int $into): void {
		foreach ($this->mapper->findAll() as $m) {
			if ($m->getLocationId() === $from) {
				$m->setLocationId($into);
				$this->mapper->update($m);
			}
		}
		$this->locationChanged($into);
	}
}
