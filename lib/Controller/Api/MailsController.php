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
use OCA\LeiterrundeVeranstaltungen\Db\EventMail;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailRecipientMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplate;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailTemplateFollowService;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/** Emails to the families of an event, the confirmation of an event, and templates. */
class MailsController extends ApiController {
	/** Seconds spent on sending right away; the background job sends the rest. */
	private const SEND_NOW = 15;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $events,
		private EventMailMapper $mails,
		private EventMailRecipientMapper $recipients,
		private MailTemplateMapper $templates,
		private EventMailService $service,
		private MailContext $context,
		private EventSyncService $sync,
		private ModuleConfigService $config,
		private AuditService $audit,
		private IMailer $mailer,
		private RegistrationAccessService $access,
		private MailTemplateFollowService $follow,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	private function requireAccess(): void {
		$this->perm->require('messages.send');
		$this->perm->require('registrations.read');
	}

	/** Messages name the families and their addresses, so they are for the team of the event. */
	private function requireTeam(int $eventId): void {
		$this->requireAccess();
		$this->access->requireDetails($eventId);
	}

	/* ---- Emails of an event ---- */

	#[NoAdminRequired]
	public function index(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->requireAccess();
			$event = $this->events->find($id);
			return $this->overview($event);
		});
	}

	private function overview(Event $event): array {
		$context = $this->context->values($event);
		$confirmation = MailText::confirmationText($event);
		// Without the team, only the confirmation of the event is left, without any family.
		$team = $this->access->seesDetails($event->getId());
		$candidates = $team ? $this->service->candidates($event) : [];
		$names = [];
		foreach ($candidates as $c) {
			$names[$c['registration']->getId()] = $c['registration']->getName();
		}
		return [
			'mails' => array_map(fn (EventMail $m) => $this->mailRow($m, $names), $team ? $this->mails->findForEvent($event->getId()) : []),
			'recipients' => array_map(static fn (array $c) => [
				'id' => $c['registration']->getId(),
				'name' => $c['registration']->getName(),
				'status' => $c['registration']->getStatus(),
				'email' => $c['email'],
			], $candidates),
			'fields' => (object)MailText::fields($event),
			'event_values' => (object)array_diff_key(MailText::eventValues($event, $context), MailText::fields($event)),
			// Values that are used unless the event has its own.
			'auto' => (object)array_filter(array_intersect_key($context, array_flip(MailText::AUTO)), static fn (string $v) => $v !== ''),
			'known' => ['message' => MailText::known(false), 'confirmation' => MailText::known(true)],
			'confirmation' => $confirmation,
			'confirmation_missing' => $confirmation === null ? [] : MailText::missing($confirmation['subject'] . $confirmation['body'], $event, $context),
			// null: nothing was ever sent to the website, so nobody knows.
			'website_ready' => $this->sync->websiteHas('confirmation_mail'),
			'my_email' => (string)$this->perm->requireLoggedIn()->getEMailAddress(),
		];
	}

	/** @param array<int, string> $names */
	private function mailRow(EventMail $mail, array $names): array {
		$row = $mail->jsonSerialize();
		unset($row['request_id'], $row['registration_ids']);
		$row['planned_for'] = $mail->getAudience() === EventMail::TO_SELECTED ? count($mail->selectedIds()) : null;
		$row['recipients'] = array_map(static fn ($r) => [
			'name' => $names[$r->getRegistrationId()] ?? null,
			'status' => $r->getStatus(),
			'error' => in_array($r->getError(), ['no_address', 'not_sent', 'missing', 'unclear', 'internal'], true) ? $r->getError() : null,
			'changed_at' => $r->getChangedAt(),
			'family' => substr((string)$r->getAddressHash(), 0, 12),
		], $this->recipients->findForMail($mail->getId()));
		return $row;
	}

	/** @param array<string, string> $fields */
	#[NoAdminRequired]
	public function create(
		int $id,
		string $subject = '',
		string $body = '',
		array $fields = [],
		string $audience = '',
		array $registration_ids = [],
		bool $auto_later = false,
		?int $send_at = null,
		string $request_id = '',
		?int $expected = null,
	): JSONResponse {
		return $this->wrap(function () use ($id, $subject, $body, $fields, $audience, $registration_ids, $auto_later, $send_at, $request_id, $expected) {
			$this->requireTeam($id);
			$event = $this->saveFields($this->events->find($id), $fields);
			$user = $this->perm->requireLoggedIn();
			$mail = $this->service->create($event, compact('subject', 'body', 'audience', 'registration_ids', 'auto_later', 'send_at', 'request_id', 'expected'), $user->getUID(), $user->getEMailAddress());
			$this->audit->diff('event_mail', $mail->getId(), null, ['_action' => 'created', 'event_id' => $id, 'audience' => $audience, 'auto_later' => $auto_later]);
			if ($mail->getStatus() === EventMail::STARTED) {
				$this->service->deliver(self::SEND_NOW, $mail->getId());
			}
			return ['id' => $mail->getId()] + $this->overview($event);
		});
	}

	/** What a family will read. Nothing is stored or sent. */
	#[NoAdminRequired]
	public function preview(int $id, string $subject = '', string $body = '', array $fields = [], bool $confirmation = false, ?int $registration_id = null): JSONResponse {
		return $this->wrap(function () use ($id, $subject, $body, $fields, $confirmation, $registration_id) {
			$confirmation ? $this->requireAccess() : $this->requireTeam($id);
			return $this->example($id, $subject, $body, $fields, $confirmation, $registration_id);
		});
	}

	/** The same text as in the preview, sent only to the person who asked for it. */
	#[NoAdminRequired]
	public function test(int $id, string $subject = '', string $body = '', array $fields = [], bool $confirmation = false, ?int $registration_id = null): JSONResponse {
		return $this->wrap(function () use ($id, $subject, $body, $fields, $confirmation, $registration_id) {
			$confirmation ? $this->requireAccess() : $this->requireTeam($id);
			$email = (string)$this->perm->requireLoggedIn()->getEMailAddress();
			if ($email === '' || !$this->mailer->validateMailAddress($email)) {
				throw new ApiException('Your Nextcloud account has no email address', 422);
			}
			$text = $this->example($id, $subject, $body, $fields, $confirmation, $registration_id);
			$text['subject'] = '[Test] ' . $text['subject'];
			try {
				$this->service->sendOne($email, '', $text, null);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde event mail test failed: ' . $e::class);
				throw new ApiException('Nextcloud could not send the email. Please check the email server in the administration settings.', 503);
			}
			return ['email' => $email];
		});
	}

	private function example(int $id, string $subject, string $body, array $fields, bool $confirmation, ?int $registrationId): array {
		$event = $this->events->find($id);
		$event->setMailFields(MailText::mergeFields($event, $fields)); // only in memory
		$text = MailText::validate($subject, $body);
		$this->service->requireComplete($text['subject'] . $text['body'], $event, $confirmation);
		$candidates = $this->service->candidates($event);
		$one = array_values(array_filter($candidates, static fn (array $c) => $c['registration']->getId() === $registrationId))[0] ?? $candidates[0] ?? null;
		if ($one === null) {
			$r = new \OCA\LeiterrundeVeranstaltungen\Db\Registration();
			$r->setName('Mia Muster');
			$r->setPrice($event->getFee());
			$one = ['registration' => $r, 'email' => null, 'guardian' => 'Max Muster'];
		}
		if ($confirmation) {
			$values = [
				'kind' => MailText::line($one['registration']->getName()),
				'zahlung' => $event->getBankAccountId() === null ? '[Beitrag, Bankverbindung aus den Plugin-Einstellungen und Verwendungszweck]' : '[Beitrag, Bankverbindung der Veranstaltung und Verwendungszweck]',
				'überweisung' => '[Beitrag und Verwendungszweck]',
				'familie' => '[Link zur Familienseite]',
				'widerruf' => '[Link zum Widerruf]',
				'kontakt' => '[Kontakt aus den Plugin-Einstellungen]',
			] + MailText::eventValues($event, $this->context->values($event));
			return ['subject' => MailText::line(MailText::fill($text['subject'], $values)), 'body' => MailText::fill(MailText::sections($text['body'], $values), $values)];
		}
		// Siblings with the same address share one message.
		$family = array_values(array_filter($candidates, static fn (array $c) => $c['email'] !== null && $one['email'] !== null
			&& mb_strtolower($c['email']) === mb_strtolower($one['email']) && $c['registration']->getStatus() === $one['registration']->getStatus()));
		return $this->service->render($text['subject'], $text['body'], $event, $family === [] ? [$one] : $family);
	}

	#[NoAdminRequired]
	public function stop(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->requireAccess();
			$mail = $this->mails->find($id);
			$this->requireTeam($mail->getEventId());
			$mail = $this->service->stop($mail);
			$this->audit->diff('event_mail', $id, null, ['_action' => 'stopped']);
			return $this->overview($this->events->find($mail->getEventId()));
		});
	}

	#[NoAdminRequired]
	public function retry(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->requireAccess();
			$mail = $this->mails->find($id);
			$this->requireTeam($mail->getEventId());
			$event = $this->events->find($mail->getEventId());
			$this->service->retry($mail, $event);
			$this->audit->diff('event_mail', $id, null, ['_action' => 'retried']);
			$this->service->deliver(self::SEND_NOW, $id);
			return $this->overview($event);
		});
	}

	/** Own confirmation email of an event; an empty text returns to the usual one. */
	#[NoAdminRequired]
	public function confirmation(int $id, string $subject = '', string $body = '', array $fields = []): JSONResponse {
		return $this->wrap(function () use ($id, $subject, $body, $fields) {
			$this->requireAccess();
			$event = $this->events->find($id);
			$text = null;
			if (trim($subject) !== '' || trim($body) !== '') {
				$text = MailText::validate($subject, $body);
				$event->setMailFields(MailText::mergeFields($event, $fields));
				$this->service->requireComplete($text['subject'] . $text['body'], $event, true);
			}
			$event->setMailConfirmation($text === null ? null : (string)json_encode($text, JSON_UNESCAPED_UNICODE));
			$result = $this->store($event);
			$this->audit->diff('event', $id, null, ['_action' => $text === null ? 'confirmation_mail_removed' : 'confirmation_mail_changed']);
			return ['sync_result' => $result] + $this->overview($event);
		});
	}

	private function saveFields(Event $event, array $fields): Event {
		$merged = MailText::mergeFields($event, $fields);
		if ($fields !== [] && $merged !== (string)$event->getMailFields()) {
			$event->setMailFields($merged);
			$this->store($event);
		}
		return $event;
	}

	/** The website keeps a copy of the confirmation, so it has to hear about changes. */
	private function store(Event $event): ?array {
		$event->setUpdatedAt(time());
		if ($event->getStatus() === 'published') {
			$event->setSyncPending(true);
			return $this->sync->push($event);
		}
		$this->events->update($event);
		return null;
	}

	/** Bank accounts to choose from, for an event or an event template. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function bankAccounts(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			return [
				'available' => $this->context->hasAccounts(),
				'accounts' => array_map(static fn (array $a) => ['id' => $a['id'], 'name' => $a['name'], 'iban_end' => substr(str_replace(' ', '', $a['iban']), -4), 'holder' => $a['holder']], $this->context->accounts()),
			];
		});
	}

	/* ---- Templates and sender ---- */

	#[NoAdminRequired]
	public function templates(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('messages.send');
			return [
				'own' => $this->templates->findAll(),
				'builtin' => MailText::builtin(),
				'sender_name' => $this->config->get('mail_sender_name'),
				'default_sender_name' => $this->context->senderName(),
				'reply_to' => $this->config->get('mail_reply_to'),
				'insurance' => $this->config->get('mail_insurance'),
				'footer' => $this->config->get('mail_footer'),
				'default_footer' => MailText::FOOTER,
			];
		});
	}

	#[NoAdminRequired]
	public function templateCreate(string $name = '', string $subject = '', string $body = ''): JSONResponse {
		return $this->wrap(function () use ($name, $subject, $body) {
			$this->perm->require('messages.send');
			$t = $this->templates->insert(self::fillTemplate(new MailTemplate(), $name, $subject, $body));
			$this->audit->diff('mail_template', $t->getId(), null, ['_action' => 'created']);
			return $t;
		});
	}

	#[NoAdminRequired]
	public function templateUpdate(int $id, string $name = '', string $subject = '', string $body = ''): JSONResponse {
		return $this->wrap(function () use ($id, $name, $subject, $body) {
			$this->perm->require('messages.send');
			$t = $this->templates->find($id);
			$old = ['subject' => $t->getSubject(), 'body' => $t->getBody()];
			$t = $this->templates->update(self::fillTemplate($t, $name, $subject, $body));
			$events = $this->follow->follow($t, $old, date('Y-m-d'));
			$this->audit->diff('mail_template', $id, null, ['_action' => 'changed', 'events' => $events['updated']]);
			return ['events' => $events] + $t->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function templateDelete(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('messages.send');
			$this->templates->delete($this->templates->find($id));
			$this->audit->diff('mail_template', $id, null, ['_action' => 'deleted']);
			return ['ok' => true];
		});
	}

	private static function fillTemplate(MailTemplate $t, string $name, string $subject, string $body): MailTemplate {
		$name = MailText::line($name);
		if ($name === '' || mb_strlen($name) > 100) {
			throw new ApiException('Please enter a name for the template', 422);
		}
		$text = MailText::validate($subject, $body);
		$t->setName($name);
		$t->setSubject($text['subject']);
		$t->setBody($text['body']);
		$t->setUpdatedAt(time());
		return $t;
	}

	#[NoAdminRequired]
	public function sender(string $sender_name = '', string $reply_to = '', ?string $footer = null): JSONResponse {
		return $this->wrap(function () use ($sender_name, $reply_to, $footer) {
			$this->perm->require('messages.send');
			$this->perm->require('events.write');
			$name = MailText::line(str_replace(['<', '>', '"'], ' ', $sender_name));
			$replyTo = trim($reply_to);
			if (mb_strlen($name) > 100 || ($replyTo !== '' && !$this->mailer->validateMailAddress($replyTo))) {
				throw new ApiException('Please check the name and the email address', 422);
			}
			$footer = $footer === null ? $this->config->get('mail_footer') : MailText::setting($footer);
			if ($name !== $this->config->get('mail_sender_name')) {
				$this->config->set('mail_sender_name', $name);
				$this->events->markPublishedForSync(); // {absender} is part of the confirmations
			}
			$this->config->set('mail_reply_to', $replyTo);
			if ($footer !== $this->config->get('mail_footer')) {
				$this->config->set('mail_footer', $footer);
				$this->config->set('consent_terms_push', '1');
				$this->sync->pushTerms();
			}
			return ['ok' => true];
		});
	}

	/** {versicherung} for all events. */
	#[NoAdminRequired]
	public function insurance(string $insurance = ''): JSONResponse {
		return $this->wrap(function () use ($insurance) {
			$this->perm->require('messages.send');
			$this->perm->require('events.write');
			$text = MailText::setting($insurance);
			if ($text !== $this->config->get('mail_insurance')) {
				$this->config->set('mail_insurance', $text);
				$this->events->markPublishedForSync();
			}
			return ['ok' => true];
		});
	}
}
