<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Day plan of an event. events.read: see it, also in the Crew app. events.write: change it. */
class ScheduleController extends ApiController {
	private const FIELDS = ['date', 'dates', 'start_time', 'end_time', 'title', 'description', 'location', 'group_name', 'duty', 'person_ids', 'same_days'];

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private ScheduleService $schedule,
		private EventTemplateService $templates,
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

	/** Fill the chosen days with the normal day of an event template. */
	#[NoAdminRequired]
	public function fromTemplate(int $id, string $template, array $dates): JSONResponse {
		return $this->wrap(function () use ($id, $template, $dates) {
			$this->perm->require('events.write');
			$event = $this->events->find($id);
			$plan = $this->templates->get($template)['day_plan'] ?? [];
			if ($plan === []) {
				throw new ApiException('This template has no normal day yet', 422);
			}
			$count = $this->schedule->applyPlan($event, $plan, $dates);
			$this->audit->diff('event', $id, ['day_plan' => null], ['day_plan' => $template . ': ' . $count]);
			return ['created' => $count];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function duties(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			return $this->schedule->roster($this->events->find($id));
		});
	}

	#[NoAdminRequired]
	public function saveDuties(int $id, array $duties): JSONResponse {
		return $this->wrap(function () use ($id, $duties) {
			$this->perm->require('events.write');
			$event = $this->events->find($id);
			$text = static fn (array $rows) => array_map(static fn (array $r) => [$r['date'], $r['duty'], $r['person_id']], $rows);
			$before = $text($this->schedule->roster($event));
			$rows = $this->schedule->saveRoster($event, $duties);
			$this->audit->diff('event', $id, ['duties' => $before], ['duties' => $text($rows)]);
			return $rows;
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
