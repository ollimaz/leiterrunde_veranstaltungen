<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\Attendance;
use OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ScheduleEntryMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Finished events, and who took part how often. */
class ArchiveController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private RegistrationMapper $registrations,
		private AttendanceMapper $attendance,
		private ScheduleEntryMapper $schedule,
		private PersonMapper $persons,
		private EventArchiveService $archive,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	/** The archive, and the visits of whoever asks. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			// Like RegistrationAccessService: only a linked account counts, not the same email address.
			$me = $this->persons->findByUserId($this->perm->requireLoggedIn()->getUID());
			return [
				'events' => array_map(self::row(...), $this->events->findArchived()),
				'visits' => $me === null ? null : array_map(static fn (Attendance $a) => $a->visit(), $this->attendance->findForPersons([$me->getId()])[$me->getId()] ?? []),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$event = $this->events->findArchivedById($id);
			$team = [];
			foreach ($this->attendance->findForEvent($id) as $a) {
				if ($a->getPersonId() === null) {
					continue;
				}
				try {
					$p = $this->persons->find($a->getPersonId());
					$team[] = ['name' => trim($p->getFirstName() . ' ' . $p->getLastName()), 'role' => $a->getRole()];
				} catch (\Throwable) {
					// no longer in the core app
				}
			}
			return self::row($event) + [
				'participants' => count(array_filter($this->registrations->findForEvent($id), static fn ($r) => $r->getStatus() === 'active')),
				'team' => $team,
				'schedule' => array_map(static fn ($s) => [
					'day' => $s->getDay(), 'start_time' => $s->getStartTime(), 'end_time' => $s->getEndTime(),
					'title' => $s->getTitle(), 'location' => $s->getLocation(),
				], $this->schedule->findForEvent($id)),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function status(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			return $this->archive->status($this->events->find($id), date('Y-m-d'));
		});
	}

	#[NoAdminRequired]
	public function create(int $id, bool $unpaid_ok = false): JSONResponse {
		return $this->wrap(function () use ($id, $unpaid_ok) {
			$this->perm->require('events.write');
			$this->archive->archive($id, $unpaid_ok, date('Y-m-d'));
			return ['ok' => true];
		});
	}

	private static function row(Event $e): array {
		return [
			'id' => $e->getId(), 'title' => $e->getTitle(), 'start_date' => $e->getStartDate(), 'end_date' => $e->getEndDate(),
			'location' => $e->getLocation(), 'archived_at' => $e->getArchivedAt(),
		];
	}
}
