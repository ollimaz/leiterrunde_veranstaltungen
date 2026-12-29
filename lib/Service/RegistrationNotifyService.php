<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/** Tells the team of an event about a new registration from the website. */
class RegistrationNotifyService {
	public const SUBJECT = 'registration_new';
	public const OBJECT = 'registration';

	public function __construct(
		private IManager $notifications,
		private SettingsService $settings,
		private EventTeamMapper $team,
		private PersonMapper $persons,
		private RegistrationAccessService $access,
		private LoggerInterface $logger,
	) {
	}

	/** Never throws: the registration is already stored and must go through. */
	public function registered(Registration $r): void {
		try {
			if (!$this->settings->getBool('notify_nc')) {
				return;
			}
			$uids = $this->recipients($r->getEventId());
			if ($uids === []) {
				return;
			}
			$flush = $this->notifications->defer();
			try {
				foreach ($uids as $uid) {
					// Only the ID: the notifier reads the rest, so nothing about the child is copied.
					$n = $this->notifications->createNotification();
					$n->setApp(Application::APP_ID)
						->setUser($uid)
						->setDateTime(new \DateTime())
						->setObject(self::OBJECT, (string)$r->getId())
						->setSubject(self::SUBJECT);
					$this->notifications->notify($n);
				}
			} finally {
				if ($flush) {
					$this->notifications->flush();
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde: Benachrichtigung über eine Anmeldung fehlgeschlagen: ' . $e->getMessage());
		}
	}

	/** @return string[] linked accounts of the team that may see the registration */
	private function recipients(int $eventId): array {
		$uids = [];
		foreach ($this->team->findForEvent($eventId) as $member) {
			try {
				$uid = (string)$this->persons->find($member->getPersonId())->getNcUserId();
			} catch (\Throwable) {
				continue;
			}
			if ($uid !== '' && $this->access->userSeesDetails($uid, $eventId)) {
				$uids[$uid] = $uid;
			}
		}
		return array_values($uids);
	}
}
