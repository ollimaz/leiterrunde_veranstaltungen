<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Finds addresses with Nominatim, the free search of OpenStreetMap.
 * Its rules (https://operations.osmfoundation.org/policies/nominatim/): at most one request
 * per second, no search while typing, keep the results, name the app, and be able
 * to change the service without an update: app config "geocoder_url", "off" switches it off.
 */
class GeocodeService {
	private const URL = 'https://nominatim.openstreetmap.org/search';
	private const KEEP = 30 * 86400;

	public function __construct(
		private IClientService $clients,
		private ModuleConfigService $config,
		private ICacheFactory $caches,
		private LoggerInterface $logger,
	) {
	}

	/** @return array<array{label: string, address: string, lat: float, lon: float}> */
	public function search(string $query): array {
		$query = trim((string)preg_replace('/\s+/u', ' ', $query));
		if (mb_strlen($query) < 3 || mb_strlen($query) > 200) {
			throw new ApiException('Please enter an address or a place', 422);
		}
		$url = $this->config->get('geocoder_url', self::URL);
		if (!str_starts_with($url, 'https://')) {
			throw new ApiException('The address search is switched off', 503);
		}
		$cache = $this->caches->createDistributed(Application::APP_ID . '-geocode');
		$key = hash('sha256', $url . "\n" . mb_strtolower($query));
		$known = $cache->get($key);
		if (is_array($known)) {
			return $known;
		}
		$this->waitForTurn();
		try {
			$res = $this->clients->newClient()->get($url, [
				'query' => ['q' => $query, 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => 6, 'accept-language' => 'de'],
				'headers' => ['User-Agent' => 'LeiterrundeVeranstaltungen (Nextcloud app, address search for events)'],
				'timeout' => 10,
			]);
			$rows = json_decode((string)$res->getBody(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde address search: ' . $e->getMessage());
			throw new ApiException('The address search does not answer. You can also click on the map.', 502);
		}
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (is_array($row) && is_numeric($row['lat'] ?? null) && is_numeric($row['lon'] ?? null) && is_string($row['display_name'] ?? null)) {
				$out[] = [
					'label' => mb_substr($row['display_name'], 0, 500),
					'address' => mb_substr(self::address(is_array($row['address'] ?? null) ? $row['address'] : []), 0, 255),
					'lat' => round((float)$row['lat'], 6),
					'lon' => round((float)$row['lon'], 6),
				];
			}
		}
		$cache->set($key, $out, self::KEEP);
		return $out;
	}

	/** "Musterstraße 3, 12345 Musterstadt", as on a letter. */
	public static function address(array $a): string {
		$first = static function (string ...$keys) use ($a): string {
			foreach ($keys as $k) {
				if (is_string($a[$k] ?? null) && $a[$k] !== '') {
					return $a[$k];
				}
			}
			return '';
		};
		$street = trim($first('road', 'pedestrian', 'footway', 'path', 'hamlet', 'isolated_dwelling') . ' ' . $first('house_number'));
		$town = trim($first('postcode') . ' ' . $first('city', 'town', 'village', 'municipality', 'county'));
		return implode(', ', array_filter([$street, $town], static fn (string $s) => $s !== ''));
	}

	private function waitForTurn(): void {
		$last = (float)$this->config->get('geocoder_last', '0');
		$wait = $last + 1.1 - microtime(true);
		if ($wait > 0) {
			usleep((int)(min($wait, 1.1) * 1000000));
		}
		$this->config->set('geocoder_last', (string)microtime(true));
	}
}
