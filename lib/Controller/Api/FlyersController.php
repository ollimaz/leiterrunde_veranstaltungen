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
use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class FlyersController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventFlyerMapper $flyerMapper,
		private EventMapper $eventMapper,
		private DocumentStorageService $storage,
		private AuditService $audit,
		private EventSyncService $sync,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$this->eventMapper->find($id);
			$seeAll = $this->canReview() || $this->perm->has('events.write', $this->perm->requireLoggedIn()->getUID());
			$out = [];
			foreach ($this->flyerMapper->findForEvent($id) as $flyer) {
				if (!$seeAll && $flyer->getStatus() !== EventFlyer::STATUS_APPROVED) {
					continue;
				}
				$out[] = $flyer->jsonSerialize();
			}
			return $out;
		});
	}

	#[NoAdminRequired]
	public function upload(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$event = $this->eventMapper->find($id);
			$uid = $this->perm->requireLoggedIn()->getUID();
			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload) || empty($upload['tmp_name']) || !is_file($upload['tmp_name'])) {
				throw new ApiException('No file uploaded', 422);
			}
			$origName = basename((string)($upload['name'] ?? 'flyer.pdf'));
			if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'pdf') {
				throw new ApiException('Only PDF flyers are allowed', 422);
			}
			$stored = $this->storage->store('event_flyer', $uid, $upload, $this->flyerVars($event->getId()));
			$flyer = new EventFlyer();
			$flyer->setEventId($event->getId());
			$flyer->setFileId($stored['file_id']);
			$flyer->setFileOwner($stored['file_owner']);
			$flyer->setFileName($stored['file_name']);
			$flyer->setOrigName(mb_substr($origName, 0, 255));
			$flyer->setStatus(EventFlyer::STATUS_PENDING);
			$flyer->setUploadedBy($uid);
			$flyer->setUploadedAt(time());
			$flyer = $this->flyerMapper->insert($flyer);
			$this->audit->diff('event_flyer', $flyer->getId(), null, $flyer->jsonSerialize());
			return $flyer->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function approve(int $id): JSONResponse {
		return $this->review($id, EventFlyer::STATUS_APPROVED);
	}

	#[NoAdminRequired]
	public function reject(int $id): JSONResponse {
		return $this->review($id, EventFlyer::STATUS_REJECTED);
	}

	private function review(int $id, string $status): JSONResponse {
		return $this->wrap(function () use ($id, $status) {
			$this->perm->require('flyer.approve');
			$actor = $this->perm->requireLoggedIn()->getUID();
			$flyer = $this->flyerMapper->find($id);
			$note = trim((string)$this->request->getParam('note', ''));
			if (mb_strlen($note) > 500) {
				throw new ApiException('Review note too long', 422);
			}
			$sha256 = $status === EventFlyer::STATUS_APPROVED ? $this->pdfChecksum($flyer) : null;
			$before = $flyer->jsonSerialize();
			$flyer->setStatus($status);
			$flyer->setApprovedSha256($sha256);
			$flyer->setReviewedBy($actor);
			$flyer->setReviewedAt(time());
			$flyer->setReviewNote($note !== '' ? $note : null);
			$flyer = $this->flyerMapper->update($flyer);
			$this->audit->diff('event_flyer', $flyer->getId(), $before, $flyer->jsonSerialize());
			$this->sync->announceRegistrations($flyer->getEventId()); // the website fetches the flyer
			return $flyer->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$flyer = $this->flyerMapper->find($id);
			$this->removeFile($flyer);
			$before = $flyer->jsonSerialize();
			$this->flyerMapper->delete($flyer);
			$this->audit->diff('event_flyer', $id, $before, null);
			$this->sync->announceRegistrations($flyer->getEventId());
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function file(int $id): Response {
		try {
			$this->perm->require('events.read');
			$flyer = $this->flyerMapper->find($id);
			$uid = $this->perm->requireLoggedIn()->getUID();
			$seeAll = $this->perm->has('flyer.approve', $uid) || $this->perm->has('events.write', $uid);
			if (!$seeAll && $flyer->getStatus() !== EventFlyer::STATUS_APPROVED) {
				throw new ApiException('Not found', 404);
			}
			$file = $this->storage->get($flyer->getFileOwner(), $flyer->getFileId());
			$res = new StreamResponse($file->fopen('rb'));
			$res->addHeader('Content-Type', 'application/pdf');
			$res->addHeader('Content-Disposition', "inline; filename*=UTF-8''" . rawurlencode($flyer->getOrigName() !== '' ? $flyer->getOrigName() : 'flyer.pdf'));
			$res->addHeader('X-Content-Type-Options', 'nosniff');
			return $res;
		} catch (ApiException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getStatus());
		} catch (\OCA\Leiterrunde\Exception\ForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], 403);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return new JSONResponse(['error' => 'Not found'], 404);
		} catch (\Throwable $e) {
			$this->logger->error('Leiterrunde flyer download error: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Not found'], 404);
		}
	}

	/** Binds an approval to the current file content, so a later change is not published. */
	private function pdfChecksum(EventFlyer $flyer): string {
		try {
			$file = $this->storage->get($flyer->getFileOwner(), $flyer->getFileId());
			$tooLarge = $file->getSize() > DocumentStorageService::MAX_BYTES;
			$pdf = $tooLarge ? '' : $file->getContent();
		} catch (\Throwable) {
			throw new ApiException('Flyer file could not be read', 422);
		}
		if ($tooLarge) {
			throw new ApiException('File is larger than 20 MB', 422);
		}
		if (!str_starts_with($pdf, '%PDF-')) {
			throw new ApiException('Flyer file is not a PDF', 422);
		}
		return hash('sha256', $pdf);
	}

	public function removeFile(EventFlyer $flyer): void {
		try {
			$this->storage->get($flyer->getFileOwner(), $flyer->getFileId())->delete();
		} catch (\Throwable) {
			// file already gone — keep the metadata record consistent regardless
		}
	}

	private function canReview(): bool {
		try {
			return $this->perm->has('flyer.approve', $this->perm->requireLoggedIn()->getUID());
		} catch (\Throwable) {
			return false;
		}
	}

	private function flyerVars(int $eventId): array {
		$now = new \DateTimeImmutable();
		return [
			'jahr' => $now->format('Y'), 'monat' => $now->format('m'), 'datum' => $now->format('Y-m-d'),
			'id' => (string)$eventId,
		];
	}
}
