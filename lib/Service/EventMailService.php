<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMail;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailRecipient as Recipient;
use OCA\LeiterrundeVeranstaltungen\Db\EventMailRecipientMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCP\Mail\IMailer;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Emails from the team to the families of an event.
 *
 * A family is everyone registered with the same address; it gets one message.
 * Nobody gets the same email twice: every registration has at most one row per
 * email, and the rows of a family are reserved in one step before sending.
 */
class EventMailService {
	private const MAX_ATTEMPTS = 3;
	private const STALE = 3600;
	/** Address hashes only serve to recognise a family; they go this long after the event. */
	private const FORGET_DAYS = 30;

	public function __construct(
		private EventMapper $events,
		private RegistrationMapper $registrations,
		private GuardianMapper $guardians,
		private EventMailMapper $mails,
		private EventMailRecipientMapper $recipients,
		private ModuleConfigService $config,
		private MailContext $context,
		private IMailer $mailer,
		private LoggerInterface $logger,
	) {
	}

	/* ---- Who gets it ---- */

	/**
	 * Registrations that can be written to, with the address in use.
	 * @return list<array{registration: Registration, email: ?string, guardian: string}>
	 */
	public function candidates(Event $event): array {
		$rows = array_values(array_filter(
			$this->registrations->findForEvent($event->getId()),
			static fn (Registration $r) => $r->getStatus() !== 'cancelled' && $r->getName() !== FamilyService::ANONYMIZED_NAME
		));
		$guardians = [];
		foreach ($this->guardians->findByIds(array_values(array_unique(array_filter(array_map(static fn ($r) => $r->getGuardianId(), $rows))))) as $g) {
			$guardians[$g->getId()] = $g;
		}
		$out = [];
		foreach ($rows as $r) {
			$g = $guardians[$r->getGuardianId()] ?? null;
			// The family record comes first: that is where the team corrects an address.
			$email = null;
			foreach ([$g?->getEmail(), $r->getEmail()] as $candidate) {
				$candidate = trim((string)$candidate);
				if ($email === null && $candidate !== '' && $this->mailer->validateMailAddress($candidate)) {
					$email = $candidate;
				}
			}
			$out[] = ['registration' => $r, 'email' => $email, 'guardian' => MailText::line((string)$g?->getName())];
		}
		return $out;
	}

	/** @param list<array{registration: Registration, email: ?string, guardian: string}> $candidates */
	private static function targets(EventMail $mail, array $candidates): array {
		$ids = $mail->selectedIds();
		return array_values(array_filter($candidates, static fn (array $c) => match ($mail->getAudience()) {
			EventMail::TO_CONFIRMED => $c['registration']->getStatus() === 'active',
			EventMail::TO_SELECTED => in_array($c['registration']->getId(), $ids, true),
			default => false,
		}));
	}

	/** @return int how many messages that makes */
	private static function families(array $targets): int {
		return count(array_unique(array_map(static fn (array $c) => mb_strtolower($c['email']), array_filter($targets, static fn (array $c) => $c['email'] !== null))));
	}

	private static function hash(EventMail $mail, string $email): string {
		return hash('sha256', $mail->getRequestId() . '|' . mb_strtolower($email));
	}

	/* ---- Create, stop, repeat ---- */

	/**
	 * Store an email and send it, or plan it for later.
	 * @param array{subject: string, body: string, audience: string, registration_ids: int[], auto_later: bool, send_at: ?int, request_id: string, expected: ?int} $in
	 */
	public function create(Event $event, array $in, string $uid, ?string $userEmail, ?int $now = null): EventMail {
		$now ??= time();
		if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $in['request_id'])) {
			throw new ApiException('Invalid request', 422);
		}
		$known = $this->mails->findByRequest($in['request_id']);
		if ($known !== null) {
			if ($known->getEventId() !== $event->getId()) {
				throw new ApiException('Invalid request', 422);
			}
			return $known; // double click or repeated request
		}
		$text = MailText::validate($in['subject'], $in['body']);
		$this->requireComplete($text['subject'] . $text['body'], $event, false);

		$mail = new EventMail();
		$mail->setEventId($event->getId());
		$mail->setRequestId($in['request_id']);
		$mail->setSubject($text['subject']);
		$mail->setBody($text['body']);
		if (!in_array($in['audience'], [EventMail::TO_CONFIRMED, EventMail::TO_SELECTED, EventMail::TO_LATER], true)) {
			throw new ApiException('Invalid recipients', 422);
		}
		$mail->setAudience($in['audience']);
		$mail->setAutoLater($in['auto_later'] || $in['audience'] === EventMail::TO_LATER ? 1 : 0);
		if ($mail->getAutoLater() && self::isOver($event, $now)) {
			throw new ApiException('The event is over, nobody can register later', 422);
		}
		$candidates = $this->candidates($event);
		if ($in['audience'] === EventMail::TO_SELECTED) {
			$possible = array_map(static fn (array $c) => $c['registration']->getId(), $candidates);
			$ids = array_values(array_unique(array_map('intval', $in['registration_ids'])));
			if (array_diff($ids, $possible) !== []) {
				throw new ApiException('The registrations have changed. Please check the recipients again.', 409);
			}
			$mail->setRegistrationIds((string)json_encode($ids));
		}
		$planned = $in['send_at'] !== null && $in['send_at'] > $now;
		if ($planned && ($in['audience'] === EventMail::TO_LATER || $in['send_at'] > $now + 2 * 366 * 86400)) {
			throw new ApiException('Invalid time', 422);
		}
		if ($in['audience'] !== EventMail::TO_LATER) {
			$n = self::families(self::targets($mail, $candidates));
			if ($n === 0 && !($planned && $in['audience'] === EventMail::TO_CONFIRMED)) {
				throw new ApiException('Nobody to write to', 422);
			}
			// The team confirmed a number of families. If it is another one by now, ask again.
			if (!$planned && $in['expected'] !== $n) {
				throw new ApiException('The registrations have changed. Please check the recipients again.', 409);
			}
		}
		$mail->setStatus(EventMail::PLANNED);
		$mail->setSendAt($planned ? $in['send_at'] : $now);
		$mail->setCreatedBy($uid);
		$replyTo = $this->config->get('mail_reply_to', (string)$userEmail);
		$mail->setReplyTo($replyTo !== '' && $this->mailer->validateMailAddress($replyTo) ? $replyTo : null);
		$mail->setCreatedAt($now);
		try {
			$mail = $this->mails->insert($mail);
		} catch (\OCP\DB\Exception $e) {
			// The same request arrived twice at the same moment.
			$known = $this->mails->findByRequest($in['request_id']);
			if ($known === null) {
				throw $e;
			}
			return $known;
		}
		return $planned ? $mail : $this->start($mail, $event, $now);
	}

	/** Fix the recipients. From here on only later registrations can join. */
	private function start(EventMail $mail, Event $event, int $now): EventMail {
		return $this->events->locked($event->getId(), function () use ($mail, $event, $now): EventMail {
			if (!$this->mails->changeStatus($mail->getId(), EventMail::PLANNED, EventMail::STARTED)) {
				return $this->mails->find($mail->getId());
			}
			$candidates = $this->candidates($event);
			$targets = array_map(static fn (array $c) => $c['registration']->getId(), self::targets($mail, $candidates));
			foreach ($candidates as $c) {
				if (in_array($c['registration']->getId(), $targets, true)) {
					$this->addRecipient($mail, $c, $c['email'] === null ? Recipient::FAILED : Recipient::QUEUED, $now);
				} elseif ($mail->getAutoLater() && $c['registration']->getStatus() === 'active') {
					// Already confirmed and not chosen: this is no later registration.
					$this->addRecipient($mail, $c, Recipient::SKIPPED, $now);
				}
			}
			return $this->mails->find($mail->getId());
		});
	}

	private function addRecipient(EventMail $mail, array $candidate, string $status, int $now): void {
		$row = new Recipient();
		$row->setMailId($mail->getId());
		$row->setRegistrationId($candidate['registration']->getId());
		$row->setAddressHash($candidate['email'] === null ? null : self::hash($mail, $candidate['email']));
		$row->setStatus($status);
		$row->setError($status === Recipient::FAILED ? 'no_address' : null);
		$row->setChangedAt($now);
		$this->recipients->insert($row);
	}

	/** Queue an email for registrations that were confirmed after it went out. */
	private function addLater(EventMail $mail, Event $event, int $now): void {
		$this->events->locked($event->getId(), function () use ($mail, $event, $now): void {
			if ($this->mails->find($mail->getId())->getStatus() !== EventMail::STARTED) {
				return; // stopped in the meantime
			}
			$known = [];
			$served = [];
			foreach ($this->recipients->findForMail($mail->getId()) as $row) {
				$known[$row->getRegistrationId()] = true;
				if (in_array($row->getStatus(), [Recipient::SENDING, Recipient::SENT], true)) {
					$served[(string)$row->getAddressHash()] = true;
				}
			}
			foreach ($this->candidates($event) as $c) {
				if ($c['registration']->getStatus() !== 'active' || isset($known[$c['registration']->getId()])) {
					continue;
				}
				$status = $c['email'] === null ? Recipient::FAILED
					: (isset($served[self::hash($mail, $c['email'])]) ? Recipient::COVERED : Recipient::QUEUED);
				$this->addRecipient($mail, $c, $status, $now);
			}
		});
	}

	/** Withdraw a planned email, or stop sending it to anyone who has not got it yet. */
	public function stop(EventMail $mail): EventMail {
		foreach ([EventMail::PLANNED, EventMail::STARTED] as $from) {
			$this->mails->changeStatus($mail->getId(), $from, EventMail::STOPPED);
		}
		$this->recipients->skipQueued($mail->getId());
		return $this->mails->find($mail->getId());
	}

	/** Try again where sending failed. */
	public function retry(EventMail $mail, Event $event, ?int $now = null): void {
		$now ??= time();
		if ($mail->getStatus() === EventMail::STOPPED) {
			throw new ApiException('This email was stopped', 409);
		}
		$byId = [];
		foreach ($this->candidates($event) as $c) {
			$byId[$c['registration']->getId()] = $c;
		}
		foreach ($this->recipients->findForMail($mail->getId()) as $row) {
			$c = $byId[$row->getRegistrationId()] ?? null;
			if ($row->getStatus() !== Recipient::FAILED || $c === null || $c['email'] === null) {
				continue;
			}
			$row->setAddressHash(self::hash($mail, $c['email']));
			$row->setStatus(Recipient::QUEUED);
			$row->setError(null);
			$row->setAttempts(0);
			$row->setNextAt(0);
			$row->setChangedAt($now);
			$this->recipients->update($row);
		}
	}

	public function deleteForEvent(int $eventId): void {
		foreach ($this->mails->findForEvent($eventId) as $mail) {
			$this->recipients->deleteForMail($mail->getId());
			$this->mails->delete($mail);
		}
	}

	/* ---- Text ---- */

	/** @throws ApiException if the text uses something that has no value */
	public function requireComplete(string $text, Event $event, bool $confirmation): void {
		$wrong = MailText::wrongKind($text, $confirmation);
		if ($wrong !== []) {
			throw new ApiException($confirmation ? 'Not available in the confirmation: %s' : 'Only available in the confirmation: %s', 422, ['{' . implode('}, {', $wrong) . '}']);
		}
		$missing = MailText::missing($text, $event, $this->context->values($event));
		if ($missing !== []) {
			throw new ApiException('Please fill in: %s', 422, ['{' . implode('}, {', $missing) . '}']);
		}
	}

	/**
	 * @param list<array{registration: Registration, email: ?string, guardian: string}> $family
	 * @return array{subject: string, body: string}
	 */
	public function render(string $subject, string $body, Event $event, array $family): array {
		$regs = array_map(static fn (array $c) => $c['registration'], $family);
		$names = MailText::names(array_map(static fn (Registration $r) => $r->getName(), $regs));
		$price = array_sum(array_map(static fn (Registration $r) => RegistrationApprovalService::price($event, $r), $regs));
		$guardian = array_values(array_filter(array_map(static fn (array $c) => $c['guardian'], $family)))[0] ?? '';
		$url = rtrim($this->config->get('remote_url'), '/');
		$values = [
			'kind' => $names,
			'eltern' => $guardian !== '' ? $guardian : 'liebe Familie',
			'beitrag' => number_format($price, 2, ',', '.') . ' €',
			'familie' => $url === '' ? '' : $url . '/meine-familie/',
		] + MailText::eventValues($event, $this->context->values($event));
		return [
			'subject' => MailText::line(MailText::fill($subject, $values)),
			'body' => MailText::fill(MailText::sections($body, $values), $values) . "\n\n--\nDu bekommst diese E-Mail wegen der Anmeldung von " . $names . ' für „' . MailText::line($event->getTitle()) . "“.\n\n" . ($this->config->get('mail_footer') ?: MailText::FOOTER) . "\n",
		];
	}

	/** @param array{subject: string, body: string} $text */
	public function sendOne(string $email, string $name, array $text, ?string $replyTo): void {
		$msg = $this->mailer->createMessage();
		$msg->setFrom([Util::getDefaultEmailAddress('no-reply') => $this->context->senderName()]);
		if ($replyTo !== null && $replyTo !== '') {
			$msg->setReplyTo([$replyTo]);
		}
		$msg->setTo($name === '' ? [$email] : [$email => $name]);
		$msg->setSubject($text['subject']);
		$msg->setPlainBody($text['body']);
		if ($this->mailer->send($msg) !== []) {
			// Nextcloud reports a refused address and an unreachable server alike.
			throw new \RuntimeException('not accepted');
		}
	}

	/* ---- Sending ---- */

	private static function isOver(Event $event, int $now): bool {
		return (string)($event->getEndDate() ?: $event->getStartDate()) < date('Y-m-d', $now);
	}

	/** Regular run: start planned emails, look for later registrations, send. */
	public function run(int $seconds, ?int $now = null): void {
		$now ??= time();
		$this->recipients->failStale($now - self::STALE, $now);
		foreach ([...$this->mails->findDue($now), ...$this->mails->findAutoLater()] as $mail) {
			try {
				$event = $this->events->find($mail->getEventId());
				if ($mail->getStatus() === EventMail::PLANNED) {
					$this->start($mail, $event, $now);
				} elseif (!self::isOver($event, $now)) {
					$this->addLater($mail, $event, $now);
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde event mail {id}: {error}', ['id' => $mail->getId(), 'error' => $e::class]);
			}
		}
		$this->deliver($seconds, null, $now);
		$this->recipients->forgetAddresses($this->mails->idsOfEventsBefore(date('Y-m-d', $now - self::FORGET_DAYS * 86400)));
	}

	/** Send what is queued until the time is up. The rest follows with the next run. */
	public function deliver(int $seconds, ?int $mailId = null, ?int $now = null): void {
		$now ??= time();
		$until = microtime(true) + $seconds;
		$cache = [];
		do {
			$rows = $this->recipients->findQueued($now, $mailId, 50);
			foreach ($rows as $row) {
				if (microtime(true) >= $until) {
					return;
				}
				$id = $row->getMailId();
				$claimed = $this->recipients->claim($id, (string)$row->getAddressHash(), $now);
				if ($claimed === []) {
					continue; // a sibling's row was already handled, or another process was faster
				}
				try {
					if (!isset($cache[$id])) {
						$mail = $this->mails->find($id);
						// The news about the privacy notice also goes to families of archived events.
						$event = $this->events->findAnywhere($mail->getEventId());
						$cache[$id] = ['mail' => $mail, 'event' => $event];
					}
					$this->deliverFamily($cache[$id]['mail'], $cache[$id]['event'], $claimed, $now);
				} catch (\Throwable $e) {
					$this->logger->warning('Leiterrunde event mail {id}: {error}', ['id' => $id, 'error' => $e::class]);
					$this->finish($claimed, Recipient::FAILED, 'internal', $now);
				}
			}
		} while (count($rows) === 50);
	}

	/** @param Recipient[] $rows reserved rows of one family */
	private function deliverFamily(EventMail $mail, Event $event, array $rows, int $now): void {
		$byId = [];
		foreach ($this->candidates($event) as $c) {
			$byId[$c['registration']->getId()] = $c;
		}
		// Cancelled or deleted since it was queued.
		$gone = array_filter($rows, static fn (Recipient $r) => ($byId[$r->getRegistrationId()]['email'] ?? null) === null);
		$this->finish($gone, Recipient::SKIPPED, null, $now);
		$rows = array_values(array_filter($rows, static fn (Recipient $r) => !in_array($r, $gone, true)));
		if ($rows === []) {
			return;
		}
		$family = array_map(static fn (Recipient $r) => $byId[$r->getRegistrationId()], $rows);
		if (MailText::missing($mail->getSubject() . $mail->getBody(), $event, $this->context->values($event)) !== []) {
			$this->finish($rows, Recipient::FAILED, 'missing', $now);
			return;
		}
		$text = $this->render($mail->getSubject(), $mail->getBody(), $event, $family);
		try {
			$this->sendOne($family[0]['email'], $family[0]['guardian'], $text, $mail->getReplyTo());
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde event mail {id}: sending failed: {error}', ['id' => $mail->getId(), 'error' => $e::class]);
			$attempts = max(array_map(static fn (Recipient $r) => $r->getAttempts(), $rows)) + 1;
			$last = $attempts >= self::MAX_ATTEMPTS;
			foreach ($rows as $row) {
				$row->setAttempts($attempts);
				$row->setNextAt($now + 600 * $attempts);
			}
			$this->finish($rows, $last ? Recipient::FAILED : Recipient::QUEUED, 'not_sent', $now);
			return;
		}
		$this->finish($rows, Recipient::SENT, null, $now);
	}

	/** @param Recipient[] $rows */
	private function finish(array $rows, string $status, ?string $error, int $now): void {
		foreach ($rows as $row) {
			$row->setStatus($status);
			$row->setError($error);
			$row->setChangedAt($now);
			$this->recipients->update($row);
		}
	}
}
