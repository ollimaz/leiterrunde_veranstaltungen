<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Location;
use OCA\LeiterrundeVeranstaltungen\Db\LocationMapper;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Saved locations with notes and a point on the map. An event keeps the text that
 * families read; changing a location never rewrites it, because families get an
 * email when the location of their event changes.
 */
class LocationService {
	/** What people type while the place is not decided yet. */
	private const NO_PLACE = ['', 'tbd', 'tba', 'offen', 'nochoffen', 'folgt', 'unbekannt', 'nochunbekannt', 'wirdnochbekanntgegeben'];
	private const NOTES_MAX = 10000;

	public function __construct(
		private LocationMapper $mapper,
		private EventMapper $events,
	) {
	}

	/** Two spellings of the same name: "Jugendhof Str. 3" and "jugendhof  straße 3". js/locations.mjs does the same. */
	public static function key(string $name): string {
		$s = strtr(mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
		$s = (string)preg_replace('/str(\.|\b)/u', 'strasse', $s);
		return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
	}

	public static function isPlace(string $name): bool {
		return !in_array(self::key($name), self::NO_PLACE, true);
	}

	public static function text(mixed $v, int $max, bool $lines = false): ?string {
		if ($v === null) {
			return null;
		}
		if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
			throw new ApiException('Invalid text', 422);
		}
		$v = trim($lines ? str_replace("\r\n", "\n", $v) : (string)preg_replace('/\s+/u', ' ', $v));
		if (mb_strlen($v) > $max) {
			throw new ApiException('Please use at most %s characters', 422, [$max]);
		}
		return $v === '' ? null : $v;
	}

	/** @return array[] every location with its events, newest first */
	public function list(): array {
		$events = [];
		foreach ($this->events->findWithLocation() as $row) {
			$events[(int)$row['location_id']][] = self::eventRow($row);
		}
		return array_map(static fn (Location $l) => $l->jsonSerialize() + ['events' => $events[$l->getId()] ?? []], $this->mapper->findAll());
	}

	public function show(int $id): array {
		$location = $this->mapper->find($id);
		return $location->jsonSerialize() + ['events' => array_map(self::eventRow(...), $this->events->findWithLocation($id))];
	}

	private static function eventRow(array $row): array {
		return [
			'id' => (int)$row['id'], 'title' => $row['title'], 'start_date' => $row['start_date'],
			'end_date' => $row['end_date'], 'archived' => $row['archived_at'] !== null,
		];
	}

	public function create(array $data): Location {
		$location = new Location();
		$this->fill($location, $data + ['name' => '']);
		$location->setCreatedAt(time());
		return $this->mapper->insert($location);
	}

	public function update(int $id, array $data): Location {
		$location = $this->mapper->find($id);
		$this->fill($location, $data);
		return $this->mapper->update($location);
	}

	/** The events keep their text. */
	public function delete(int $id): Location {
		$location = $this->mapper->find($id);
		$this->events->moveLocation($id, null);
		$this->mapper->delete($location);
		return $location;
	}

	/** One of two entries for the same place goes: its events, notes and point on the map move to the other. */
	public function merge(int $id, int $into): Location {
		if ($id === $into) {
			throw new ApiException('Please choose another location', 422);
		}
		$from = $this->mapper->find($id);
		$to = $this->mapper->find($into);
		$notes = array_filter([(string)$to->getNotes(), (string)$from->getNotes()], static fn (string $n) => $n !== '');
		$to->setNotes(self::text(implode("\n\n", array_unique($notes)), 2 * self::NOTES_MAX + 2, true));
		if ($to->getAddress() === null) {
			$to->setAddress($from->getAddress());
		}
		if ($to->getLat() === null) {
			$to->setLat($from->getLat());
			$to->setLon($from->getLon());
		}
		if ($from->getOnWebsite() === 0) {
			$to->setOnWebsite(0); // somebody did not want it public
		}
		$to->setUpdatedAt(time());
		$to = $this->mapper->update($to);
		$this->events->moveLocation($id, $into);
		$this->mapper->delete($from);
		return $to;
	}

	/**
	 * Connects an event with a saved location: the chosen one, else the one with the
	 * same name, else a new one if new_location is set.
	 * @param array $data fields of the event, possibly with location, location_id and new_location
	 * @return array the fields of the event without new_location and location_id
	 */
	public function connect(Event $event, array $data): array {
		$chosen = array_key_exists('location_id', $data);
		$typed = array_key_exists('location', $data);
		$id = $data['location_id'] ?? null;
		$new = !empty($data['new_location']);
		unset($data['location_id'], $data['new_location']);
		if ($id !== null) {
			try {
				$location = $this->mapper->find((int)$id);
			} catch (DoesNotExistException) {
				throw new ApiException('This location does not exist anymore', 422);
			}
			$event->setLocationId($location->getId());
			if (trim((string)($data['location'] ?? '')) === '') {
				$data['location'] = $location->getName();
			}
			return $data;
		}
		// Other apps only know the text. As long as it stays the same, so does the location.
		if (!$typed || (!$chosen && (string)$data['location'] === (string)$event->getLocation())) {
			return $data;
		}
		$name = trim((string)$data['location']);
		$location = $name === '' ? null : $this->byName($name);
		if ($location === null && $new && self::isPlace($name)) {
			$location = $this->create(['name' => $name]);
		}
		$event->setLocationId($location?->getId());
		return $data;
	}

	private function byName(string $name, ?int $except = null): ?Location {
		$key = self::key($name);
		foreach ($key === '' ? [] : $this->mapper->findAll() as $location) {
			if ($location->getId() !== $except && self::key($location->getName()) === $key) {
				return $location;
			}
		}
		return null;
	}

	/** What the website gets: address and point, nothing else. null if there is nothing to show. */
	public function forWebsite(Event $event): ?array {
		if ($event->getLocationId() === null) {
			return null;
		}
		try {
			$location = $this->mapper->find($event->getLocationId());
		} catch (DoesNotExistException) {
			return null;
		}
		if ($location->getOnWebsite() !== 1 || ($location->getAddress() === null && $location->getLat() === null)) {
			return null;
		}
		return ['address' => (string)$location->getAddress(), 'lat' => $location->getLat(), 'lon' => $location->getLon()];
	}

	private function fill(Location $location, array $data): void {
		if (array_key_exists('name', $data)) {
			$name = self::text($data['name'], 255);
			if ($name === null || self::key($name) === '') {
				throw new ApiException('Please enter a name', 422);
			}
			if ($this->byName($name, $location->getId()) !== null) {
				throw new ApiException('There is already a location with this name', 422);
			}
			$location->setName($name);
		}
		if (array_key_exists('address', $data)) {
			$location->setAddress(self::text($data['address'], 255));
		}
		if (array_key_exists('notes', $data)) {
			// A merged text may be longer than usual and can still be saved.
			$location->setNotes(self::text($data['notes'], max(self::NOTES_MAX, mb_strlen((string)$location->getNotes())), true));
		}
		if (array_key_exists('on_website', $data)) {
			$location->setOnWebsite($data['on_website'] ? 1 : 0);
		}
		if (array_key_exists('lat', $data) || array_key_exists('lon', $data)) {
			$lat = $data['lat'] ?? null;
			$lon = $data['lon'] ?? null;
			if (($lat === null) !== ($lon === null)
				|| ($lat !== null && (!is_numeric($lat) || !is_numeric($lon) || abs((float)$lat) > 90 || abs((float)$lon) > 180))) {
				throw new ApiException('Invalid point on the map', 422);
			}
			$location->setLat($lat === null ? null : round((float)$lat, 6));
			$location->setLon($lon === null ? null : round((float)$lon, 6));
		}
		$location->setUpdatedAt(time());
	}
}
