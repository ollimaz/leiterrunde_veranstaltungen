<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Notification;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private RegistrationMapper $registrations,
		private EventMapper $events,
		private RegistrationAccessService $access,
		private IUserManager $users,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Leiterrunde: events');
	}

	/**
	 * Reads the registration every time. So the notification disappears once it is
	 * deleted or cancelled, or the person no longer belongs to the team.
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() === Application::APP_ID && $notification->getSubject() === EventNotifyService::TIMELINE) {
			return $this->timeline($notification, $languageCode);
		}
		if ($notification->getApp() === Application::APP_ID && $notification->getSubject() === EventNotifyService::PHOTOS) {
			return $this->photos($notification, $languageCode);
		}
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== EventNotifyService::SUBJECT) {
			throw new UnknownNotificationException();
		}
		try {
			$r = $this->registrations->find((int)$notification->getObjectId());
			$event = $this->events->find($r->getEventId());
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		if ($r->getStatus() === 'cancelled' || !$this->access->userSeesDetails($notification->getUser(), $event->getId())) {
			throw new AlreadyProcessedException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$status = match ($r->getStatus()) {
			'active' => $l->t('Confirmed'),
			RegistrationApprovalService::WAITLISTED => $l->t('Waiting list'),
			default => $l->t('Pending approval'),
		};
		// Push services may get the subject, so the name of the child is only in the message.
		return $this->withLink($notification, $event)
			->setParsedSubject($l->t('New registration for %s', [$event->getTitle()]))
			->setParsedMessage($r->getName() . ' · ' . $status);
	}

	/** Who changed what. Disappears with the event, or once the person leaves the team. */
	private function timeline(INotification $notification, string $languageCode): INotification {
		$event = $this->eventOfTeam($notification);
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		$user = $this->users->getDisplayName($p['user']) ?? $p['user'];
		$date = (string)$l->l('date', new \DateTime($p['date']), ['width' => 'medium']);
		$message = match ($p['action']) {
			'added' => $l->t('%1$s added "%2$s", due on %3$s.', [$user, $p['label'], $date]),
			'done' => $l->t('%1$s marked "%2$s" as done.', [$user, $p['label']]),
			'deleted' => $l->t('%1$s deleted "%2$s".', [$user, $p['label']]),
			default => $l->t('%1$s changed "%2$s", due on %3$s.', [$user, $p['label'], $date]),
		};
		return $this->withLink($notification, $event)
			->setParsedSubject($l->t('Timeline of %s changed', [$event->getTitle()]))
			->setParsedMessage($message);
	}

	/** Opens the photo folder. Disappears if the event, the folder or the place in the team is gone. */
	private function photos(INotification $notification, string $languageCode): INotification {
		$event = $this->eventOfTeam($notification);
		if ($event->getPhotoFolderId() === null) {
			throw new AlreadyProcessedException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		return $this->withLink($notification, $event)
			->setParsedSubject($l->t('%s: upload the photos of the day', [$event->getTitle()]))
			->setParsedMessage($l->t('Did you take photos today? Upload them to the photo folder now, so that nothing gets lost.'))
			->setLink($this->urlGenerator->getAbsoluteURL('/index.php/f/' . $event->getPhotoFolderId()));
	}

	/** @throws AlreadyProcessedException */
	private function eventOfTeam(INotification $notification): Event {
		try {
			$event = $this->events->find((int)$notification->getObjectId());
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		if (!$this->access->userSeesTimeline($notification->getUser(), $event->getId())) {
			throw new AlreadyProcessedException();
		}
		return $event;
	}

	private function withLink(INotification $notification, Event $event): INotification {
		return $notification
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')))
			->setLink($this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#/detail/' . $event->getId());
	}
}
