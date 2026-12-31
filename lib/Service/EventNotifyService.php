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
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/** Tells the team of an event about new registrations, changes of the timeline and photos to upload. */
class EventNotifyService {
	public const SUBJECT = 'registration_new';
	public const OBJECT = 'registration';
	public const TIMELINE = 'timeline_changed';
	public const TIMELINE_OBJECT = 'timeline';
	public const PHOTOS = 'photos_reminder';
	public const PHOTOS_OBJECT = 'photos';
	/** Changes count from this many days before an entry is due. */
	private const TIMELINE_DAYS = 3;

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
		// Only the ID: the notifier reads the rest, so nothing about the child is copied.
		$this->send(fn () => $this->recipients($r->getEventId(), $this->access->userSeesDetails(...)),
			static fn (INotification $n) => $n->setObject(self::OBJECT, (string)$r->getId()), self::SUBJECT, []);
	}

	/**
	 * Never throws. Everyone in the team except the one who changed it gets one
	 * notification per event: a newer change replaces the older one.
	 * @param string $action added, changed, done or deleted
	 * @param ?string $dueBefore the date before the change, if it had another one
	 */
	public function timelineChanged(Event $event, EventMilestone $m, string $action, string $actor, string $today, ?string $dueBefore = null): void {
		if (!self::isUrgent($event, [$m->getDueDate(), $dueBefore], $today)) {
			return;
		}
		$eventId = $event->getId();
		$this->send(fn () => array_diff($this->recipients($eventId, $this->access->userSeesTimeline(...)), [$actor]),
			static fn (INotification $n) => $n->setObject(self::TIMELINE_OBJECT, (string)$eventId), self::TIMELINE,
			// The entry may be gone when this is read, so its name and date are kept here.
			['action' => $action, 'label' => $m->getLabel(), 'date' => $m->getDueDate(), 'user' => $actor], true);
	}

	/**
	 * Never throws. The reminder of today replaces the one of yesterday.
	 * @param \Closure(string): bool $canUpload
	 */
	public function photosOfTheDay(Event $event, \Closure $canUpload): void {
		$this->send(fn () => $this->recipients($event->getId(), fn (string $uid, int $id): bool => $this->access->userSeesTimeline($uid, $id) && $canUpload($uid)),
			static fn (INotification $n) => $n->setObject(self::PHOTOS_OBJECT, (string)$event->getId()), self::PHOTOS, [], true);
	}

	/**
	 * Planning long before is normal and tells nobody. It matters while the event is
	 * running, or if the entry is or was due within the next days.
	 * @param array<?string> $dates
	 */
	private static function isUrgent(Event $event, array $dates, string $today): bool {
		if ($event->getStartDate() <= $today && $today <= EventArchiveService::lastDay($event)) {
			return true;
		}
		$limit = (new \DateTimeImmutable($today))->modify('+' . self::TIMELINE_DAYS . ' days')->format('Y-m-d');
		foreach ($dates as $date) {
			if ($date !== null && $date >= $today && $date <= $limit) {
				return true;
			}
		}
		return false;
	}

	private function send(\Closure $recipients, \Closure $about, string $subject, array $parameters, bool $replace = false): void {
		try {
			if (!$this->settings->getBool('notify_nc')) {
				return;
			}
			$uids = $recipients();
			if ($uids === []) {
				return;
			}
			$flush = $this->notifications->defer();
			try {
				foreach ($uids as $uid) {
					$n = $about($this->notifications->createNotification()->setApp(Application::APP_ID)->setUser($uid));
					if ($replace) {
						$this->notifications->markProcessed($n);
					}
					$this->notifications->notify($n->setDateTime(new \DateTime())->setSubject($subject, $parameters));
				}
			} finally {
				if ($flush) {
					$this->notifications->flush();
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde: Benachrichtigung zu einer Veranstaltung fehlgeschlagen: ' . $e->getMessage());
		}
	}

	/**
	 * @param \Closure(string, int): bool $maySee
	 * @return string[] linked accounts of the team that may see it
	 */
	private function recipients(int $eventId, \Closure $maySee): array {
		$uids = [];
		foreach ($this->team->findForEvent($eventId) as $member) {
			try {
				$uid = (string)$this->persons->find($member->getPersonId())->getNcUserId();
			} catch (\Throwable) {
				continue;
			}
			if ($uid !== '' && $maySee($uid, $eventId)) {
				$uids[$uid] = $uid;
			}
		}
		return array_values($uids);
	}
}
