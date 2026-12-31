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
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\TemplateChangeService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Lets existing events take over what their template got later. */
class TemplateChangesController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private EventTemplateService $templates,
		private TemplateChangeService $changes,
		private EventSyncService $sync,
		private EventNotifyService $notify,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	/** Events that are not over yet and differ from their template. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			$today = date('Y-m-d');
			$known = array_column($this->templates->list(), 'id');
			$out = [];
			foreach ($this->events->findAll() as $event) {
				if (EventArchiveService::lastDay($event) < $today) {
					continue;
				}
				// The template can be deleted in the meantime.
				$row = $this->present($event, in_array($event->getEventType(), $known, true) ? $event->getEventType() : TemplateChangeService::NO_TEMPLATE, $today);
				if ($row['changes'] !== []) {
					$out[] = $row;
				}
			}
			return array_reverse($out); // the next event first
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id, string $template): JSONResponse {
		return $this->wrap(function () use ($id, $template) {
			$this->perm->require('events.write');
			return $this->present($this->events->find($id), $template, date('Y-m-d'));
		});
	}

	#[NoAdminRequired]
	public function apply(int $id, string $template, array $keys): JSONResponse {
		return $this->wrap(function () use ($id, $template, $keys) {
			$this->perm->require('events.write');
			$event = $this->events->find($id);
			if ($event->getArchivedAt() !== null) {
				throw new ApiException('Not found', 404);
			}
			if ($keys === []) {
				throw new ApiException('Please choose at least one entry', 422);
			}
			$today = date('Y-m-d');
			$before = $event->jsonSerialize();
			$milestones = $this->changes->apply($event, $template, $keys, $today);
			$event->setUpdatedAt(time());
			$sync = null;
			if ($event->getStatus() === 'published') {
				$event->setSyncPending(true);
				$sync = $this->sync->push($event);
			} else {
				$event = $this->events->update($event);
			}
			$this->audit->diff('event', $id, $before, $event->jsonSerialize());
			$this->audit->diff('event', $id, ['from_template' => null], ['from_template' => $template . ': ' . implode(', ', $keys)]);
			foreach ($milestones as $m) {
				$this->notify->timelineChanged($event, $m, 'added', $this->perm->requireLoggedIn()->getUID(), $today);
			}
			return $this->present($event, $template, $today) + ['sync_result' => $sync];
		});
	}

	private function present(Event $event, string $template, string $today): array {
		return ['event' => $event->jsonSerialize(), 'template' => $template, 'changes' => $this->changes->changes($event, $template, $today)];
	}
}
