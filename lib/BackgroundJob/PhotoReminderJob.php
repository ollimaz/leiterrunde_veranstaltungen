<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\BackgroundJob;

use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Every evening of an event with a photo folder, its team is reminded to upload the photos of the day. */
class PhotoReminderJob extends TimedJob {
	private const HOUR = 20;
	private const TIMEZONE = 'Europe/Berlin';
	private const LAST_DAY = 'photo_reminder_day';

	public function __construct(
		ITimeFactory $time,
		private EventMapper $events,
		private EventFolderService $folders,
		private EventNotifyService $notify,
		private ModuleConfigService $config,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(10 * 60);
	}

	protected function run($argument): void {
		try {
			$this->remind((new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone(self::TIMEZONE)));
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde PhotoReminderJob: ' . $e::class);
		}
	}

	public function remind(\DateTimeImmutable $now): void {
		$today = $now->format('Y-m-d');
		if ((int)$now->format('G') < self::HOUR || $this->config->get(self::LAST_DAY) === $today || !$this->folders->enabled(EventFolderService::PHOTOS)) {
			return;
		}
		// Saved first: rather no reminder after an error than one every ten minutes.
		$this->config->set(self::LAST_DAY, $today);
		foreach ($this->events->findAll(PHP_INT_MAX) as $event) {
			if ($event->getPhotoFolderId() !== null && $event->getStatus() !== 'cancelled' && $event->getStartDate() <= $today && $today <= EventArchiveService::lastDay($event)) {
				$this->notify->photosOfTheDay($event, fn (string $uid): bool => $this->folders->canUploadPhotos($event, $uid));
			}
		}
	}
}
