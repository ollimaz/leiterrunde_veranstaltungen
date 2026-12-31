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
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventGapsService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMilestoneService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** What is still open for the coming events: missing information and overdue timeline entries. */
class GapsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private EventMilestoneMapper $milestones,
		private EventGapsService $gaps,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	/** All events that are not over yet, the next one first. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			$today = date('Y-m-d');
			$events = array_filter($this->events->findAll(), static fn (Event $e) => EventGapsService::counts($e, $today));
			usort($events, static fn (Event $a, Event $b) => [$a->getStartDate(), $a->getId()] <=> [$b->getStartDate(), $b->getId()]);
			return array_map(fn (Event $e) => [
				'id' => $e->getId(),
				'title' => $e->getTitle(),
				'start_date' => $e->getStartDate(),
				'end_date' => $e->getEndDate(),
				'status' => $e->getStatus(),
				'overdue' => $this->overdue((int)$e->getId(), $today),
			] + $this->row($e), $events);
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$event = $this->events->find($id);
			return EventGapsService::counts($event, date('Y-m-d')) ? $this->row($event) : ['missing' => [], 'ignored' => [], 'placeholders' => []];
		});
	}

	/** The team does not need this information for the event, or needs it after all. */
	#[NoAdminRequired]
	public function update(int $id, string $key, bool $needed): JSONResponse {
		return $this->wrap(function () use ($id, $key, $needed) {
			$this->perm->require('events.write');
			$event = $this->events->find($id);
			$before = $event->jsonSerialize();
			$event = $this->gaps->setNeeded($event, $key, $needed);
			$this->audit->diff('event', $id, $before, $event->jsonSerialize());
			return $this->row($event);
		});
	}

	private function row(Event $event): array {
		return $this->gaps->forEvent($event, $this->perm->has('messages.send') && $this->perm->has('registrations.read'));
	}

	/** @return list<array{label: string, due_date: string}> */
	private function overdue(int $eventId, string $today): array {
		$late = array_filter($this->milestones->findForEvent($eventId), static fn (EventMilestone $m) => $m->getStatus() === 'open'
			&& $m->getKind() !== EventMilestoneService::ARCHIVE && $m->getDueDate() < $today);
		return array_values(array_map(static fn (EventMilestone $m) => ['label' => $m->getLabel(), 'due_date' => $m->getDueDate()], $late));
	}
}
