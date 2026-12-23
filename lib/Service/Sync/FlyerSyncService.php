<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service\Sync;

use OCA\Leiterrunde\Service\DocumentStorageService;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyer;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;

/** Hands the approved flyer of an event to the website. Read-only. */
class FlyerSyncService {
	public function __construct(
		private EventFlyerMapper $flyerMapper,
		private DocumentStorageService $storage,
	) {
	}

	/**
	 * Newest approved flyer whose content is still the approved one. Pending and rejected flyers, names of uploaders or
	 * reviewers and storage paths never leave Nextcloud.
	 *
	 * @return array{sha256: string, size: int, data?: string}|null
	 */
	public function approvedFlyer(int $eventId, string $knownSha256): ?array {
		foreach ($this->flyerMapper->findForEvent($eventId) as $flyer) {
			$approved = $flyer->getApprovedSha256();
			if ($flyer->getStatus() !== EventFlyer::STATUS_APPROVED || $approved === null) {
				continue;
			}
			try {
				$file = $this->storage->get($flyer->getFileOwner(), $flyer->getFileId());
				if ($file->getSize() > DocumentStorageService::MAX_BYTES) {
					continue;
				}
				$pdf = $file->getContent();
			} catch (\Throwable) {
				continue; // File was removed from the storage.
			}
			$sha = hash('sha256', $pdf);
			if (!hash_equals($approved, $sha)) {
				continue; // File was changed after the approval.
			}
			$result = ['sha256' => $sha, 'size' => strlen($pdf)];
			if ($sha !== $knownSha256) {
				$result['data'] = base64_encode($pdf);
			}
			return $result;
		}
		return null;
	}
}
