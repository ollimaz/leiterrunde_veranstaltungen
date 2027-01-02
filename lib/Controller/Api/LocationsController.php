<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\GeocodeService;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCA\LeiterrundeVeranstaltungen\Service\MeetupService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Saved locations: whoever sees events sees them, whoever plans events changes them. */
class LocationsController extends ApiController {
	private const FIELDS = ['name', 'address', 'lat', 'lon', 'notes', 'on_website'];

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private LocationService $locations,
		private GeocodeService $geocoder,
		private EventMapper $events,
		private EventSyncService $sync,
		private AuditService $audit,
		private MeetupService $meetups,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return $this->locations->list();
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			return $this->locations->show($id) + ['website_place' => $this->sync->websiteHas('event_place')];
		});
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			$location = $this->locations->create($this->input());
			$this->audit->diff('location', $location->getId(), null, ['_action' => 'created']);
			return new JSONResponse($location->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			return $this->change($id, fn () => $this->locations->update($id, $this->input()));
		});
	}

	#[NoAdminRequired]
	public function merge(int $id, int $into): JSONResponse {
		return $this->wrap(function () use ($id, $into) {
			$this->perm->require('events.write');
			$out = $this->change($into, fn () => $this->locations->merge($id, $into));
			$this->meetups->locationMerged($id, $into);
			$this->meetups->pushIfNeeded(date('Y-m-d'));
			$this->audit->diff('location', $id, null, ['_action' => 'merged']);
			return $out;
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$upcoming = $this->events->findPublishedAt($id, date('Y-m-d'));
			$this->meetups->locationChanged($id);
			$this->locations->delete($id);
			$this->audit->diff('location', $id, null, ['_action' => 'deleted']);
			$this->tellWebsite(array_map(static fn ($e) => $e->getId(), $upcoming));
			$this->meetups->pushIfNeeded(date('Y-m-d'));
			return ['ok' => true];
		});
	}

	/** A POST, so that addresses stay out of the log of the web server. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function search(string $q = ''): JSONResponse {
		return $this->wrap(function () use ($q) {
			$this->perm->require('events.write');
			return $this->geocoder->search($q);
		});
	}

	private function change(int $id, callable $change): array {
		$before = $this->locations->show($id);
		$location = $change();
		$this->audit->diff('location', $id, $before, $location->jsonSerialize());
		$this->tellWebsite(array_map(static fn ($e) => $e->getId(), $this->events->findPublishedAt($id, date('Y-m-d'))));
		$this->meetups->locationChanged($id);
		$this->meetups->pushIfNeeded(date('Y-m-d'));
		return $this->locations->show($id);
	}

	/** Sends coming events again. What does not get through stays pending for SyncRetryJob. */
	private function tellWebsite(array $eventIds): void {
		foreach ($eventIds as $id) {
			$this->events->markForSync($id);
		}
		foreach ($eventIds as $id) {
			if (!$this->sync->push($this->events->find($id))['ok']) {
				return;
			}
		}
	}

	private function input(): array {
		return array_intersect_key($this->request->getParams(), array_flip(self::FIELDS));
	}
}
