<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplate;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;

/**
 * Every event has its own copy of the confirmation email. As long as nobody has
 * changed that copy, it follows the email template it came from.
 */
class MailTemplateFollowService {
	public function __construct(
		private EventMapper $events,
		private MailTemplateMapper $mailTemplates,
		private EventTemplateService $templates,
		private MailContext $context,
	) {
	}

	/**
	 * Call after saving. An unchanged copy is one that still equals the old text.
	 * @param array{subject: string, body: string} $old text of the template before
	 * @return array{updated: int, incomplete: string[]} incomplete: titles of events that lack a value the new text needs
	 */
	public function follow(MailTemplate $template, array $old, string $today): array {
		$new = ['subject' => $template->getSubject(), 'body' => $template->getBody()];
		$result = ['updated' => 0, 'incomplete' => []];
		if ($new === $old) {
			return $result;
		}
		foreach ($this->events->findWithConfirmation() as $event) {
			$over = ($event->getEndDate() ?: $event->getStartDate()) < $today;
			if ($over || $event->getStatus() === Event::STATUS_ARCHIVED || MailText::confirmationText($event) !== $old || $this->usesTwin($event, $template, $old)) {
				continue;
			}
			$event->setMailConfirmation((string)json_encode($new, JSON_UNESCAPED_UNICODE));
			$event->setUpdatedAt(time());
			if ($event->getStatus() === 'published') {
				$event->setSyncPending(true); // SyncRetryJob sends it to the website
			}
			$this->events->update($event);
			$result['updated']++;
			if (MailText::missing($new['subject'] . $new['body'], $event, $this->context->values($event)) !== []) {
				$result['incomplete'][] = $event->getTitle();
			}
		}
		return $result;
	}

	/** Two email templates can have the same text: then the template of the event decides. */
	private function usesTwin(Event $event, MailTemplate $template, array $old): bool {
		$id = $this->templates->get((string)$event->getEventType())['mail_template_id'] ?? null;
		if ($id === null || (int)$id === (int)$template->getId()) {
			return false;
		}
		$other = $this->mailTemplates->findById((int)$id);
		return $other !== null && ['subject' => $other->getSubject(), 'body' => $other->getBody()] === $old;
	}
}
