<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Notification;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationNotifyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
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
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== RegistrationNotifyService::SUBJECT) {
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
		return $notification
			->setParsedSubject($l->t('New registration for %s', [$event->getTitle()]))
			->setParsedMessage($r->getName() . ' · ' . $status)
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')))
			->setLink($this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#/detail/' . $event->getId());
	}
}
