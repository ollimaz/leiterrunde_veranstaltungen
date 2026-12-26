<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Day plan of an event. events.read: see it, also in the Crew app. events.write: change it. */
class ScheduleController extends ApiController {
	private const FIELDS = ['date', 'dates', 'start_time', 'end_time', 'title', 'description', 'location', 'group_name', 'person_ids'];

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private ScheduleService $schedule,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	private function input(): array {
		return array_intersect_key($this->request->getParams(), array_flip(self::FIELDS));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			return $this->schedule->list($this->events->find($id));
		});
	}

	#[NoAdminRequired]
	public function create(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$rows = $this->schedule->create($this->events->find($id), $this->input());
			foreach ($rows as $row) {
				$this->audit->diff('event_schedule', $row['id'], null, ['_action' => 'created']);
			}
			return new JSONResponse($rows, Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(int $id, int $entry_id): JSONResponse {
		return $this->wrap(function () use ($id, $entry_id) {
			$this->perm->require('events.write');
			[$before, $after] = $this->schedule->update($this->events->find($id), $entry_id, $this->input());
			$this->audit->diff('event_schedule', $entry_id, $before, $after);
			return $after;
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id, int $entry_id): JSONResponse {
		return $this->wrap(function () use ($id, $entry_id) {
			$this->perm->require('events.write');
			$this->schedule->delete($this->events->find($id), $entry_id);
			$this->audit->diff('event_schedule', $entry_id, null, ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}
}
