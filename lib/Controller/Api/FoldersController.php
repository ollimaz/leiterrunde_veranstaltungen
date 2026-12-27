<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Folders of an event in Files, and the link for photos from the parents. */
class FoldersController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private EventFolderService $folders,
		private EventSyncService $sync,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			return $this->status($this->events->find($id));
		});
	}

	private function status(Event $event): array {
		return $this->folders->status($event, $this->perm->requireLoggedIn()->getUID(), $this->perm->has('events.write'))
			+ ['website_ready' => $this->sync->websiteHas('photo_view')];
	}

	#[NoAdminRequired]
	public function create(int $id, string $kind = ''): JSONResponse {
		return $this->wrap(function () use ($id, $kind) {
			$this->perm->require('events.write');
			if (!in_array($kind, [EventFolderService::ACTION, EventFolderService::PHOTOS], true)) {
				throw new ApiException('Unknown folder', 422);
			}
			return $this->status($this->folders->create($this->events->find($id), $kind, $this->perm->requireLoggedIn()->getUID()));
		});
	}

	/** Opens or closes one of the links for the parents. */
	#[NoAdminRequired]
	public function link(int $id, string $kind = '', bool $open = false): JSONResponse {
		return $this->wrap(function () use ($id, $kind, $open) {
			$this->perm->require('events.write');
			if (!in_array($kind, [EventFolderService::UPLOAD, EventFolderService::VIEW], true)) {
				throw new ApiException('Unknown link', 422);
			}
			$event = $this->events->find($id);
			$event = $open ? $this->folders->openLink($event, $kind, $this->perm->requireLoggedIn()->getUID()) : $this->folders->closeLink($event, $kind);
			if ($event->getStatus() === 'published' && (MailText::confirmationUses($event, 'fotolink') || MailText::confirmationUses($event, 'fotogalerie'))) {
				$event->setSyncPending(true);
				$this->sync->push($event);
			}
			return $this->status($event);
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			return $this->folders->settings();
		});
	}

	#[NoAdminRequired]
	public function saveSettings(bool $action_enabled = false, string $action_path = '', bool $photos_enabled = false, string $photos_path = ''): JSONResponse {
		return $this->wrap(function () use ($action_enabled, $action_path, $photos_enabled, $photos_path) {
			$this->perm->require('settings.manage');
			EventFolderService::validPath($photos_path); // both or none
			$this->folders->configure(EventFolderService::ACTION, $action_enabled, $action_path);
			$closed = $this->folders->enabled(EventFolderService::PHOTOS) && !$photos_enabled;
			$this->folders->configure(EventFolderService::PHOTOS, $photos_enabled, $photos_path);
			if ($closed) {
				$this->events->markPublishedForSync(); // {fotolink} and {fotogalerie} can be part of the confirmations
			}
			return $this->folders->settings();
		});
	}
}
