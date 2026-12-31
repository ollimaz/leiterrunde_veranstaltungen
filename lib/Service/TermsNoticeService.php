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
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;

/**
 * Tells families that the conditions of participation have changed. Only after
 * the team confirms it, so that fixing a typo does not write to everybody.
 *
 * Families with several coming events get one email, for their first one. The
 * emails are ordinary messages of these events, so sending again, stopping and
 * the list of recipients work as usual.
 */
class TermsNoticeService {
	private const SUBJECT = 'Unsere Teilnahmebedingungen haben sich geändert';
	private const BODY = "Hallo {eltern},\n\nwir haben unsere Teilnahmebedingungen geändert. Weil {kind} bei uns angemeldet ist, sagen wir euch Bescheid.\n\nDas hat sich geändert:\n%s\n\nDie vollständigen Teilnahmebedingungen stehen hier:\n%s\n\nIhr seid nicht einverstanden oder habt Fragen? Dann antwortet einfach auf diese E-Mail.\n\nViele Grüße\n{absender}";

	public function __construct(
		private ConsentService $consents,
		private ModuleConfigService $config,
		private EventMapper $events,
		private EventMailMapper $mails,
		private EventMailService $mail,
	) {
	}

	/**
	 * Registrations to write to, each family only with its first coming event.
	 * @return array{events: list<array{event: Event, ids: int[], families: int}>, families: int, no_email: int}
	 */
	private function targets(string $today): array {
		$events = array_filter($this->events->findAll(), static fn (Event $e) => $e->getStatus() !== 'cancelled'
			&& (string)$e->getTermsUrl() === '' && (string)($e->getEndDate() ?: $e->getStartDate()) >= $today);
		usort($events, static fn (Event $a, Event $b) => [$a->getStartDate(), $a->getId()] <=> [$b->getStartDate(), $b->getId()]);
		$out = [];
		$known = [];
		$noEmail = 0;
		foreach ($events as $event) {
			$ids = [];
			$here = [];
			foreach ($this->mail->candidates($event) as $c) {
				if ($this->consents->sawCurrentTerms($c['registration'])) {
					continue; // registered after the change
				}
				if ($c['email'] === null) {
					$noEmail++;
					continue;
				}
				$family = mb_strtolower($c['email']);
				if (!isset($known[$family])) {
					$ids[] = $c['registration']->getId();
					$here[$family] = true;
				}
			}
			$known += $here;
			if ($ids !== []) {
				$out[] = ['event' => $event, 'ids' => $ids, 'families' => count($here)];
			}
		}
		return ['events' => $out, 'families' => count($known), 'no_email' => $noEmail];
	}

	/** Whether there is a change that nobody has been told about, and whom it concerns. */
	public function state(?int $now = null): array {
		$changed = (int)$this->config->get('consent_terms_changed_at', '0');
		$open = $this->config->get('consent_terms_notice') === 'open';
		$targets = $open ? $this->targets(date('Y-m-d', $now ?? time())) : null;
		return [
			'open' => $open,
			'changed_at' => $changed,
			'families' => $targets['families'] ?? 0,
			'no_email' => $targets['no_email'] ?? 0,
			'events' => array_map(static fn (array $t) => ['title' => $t['event']->getTitle(), 'families' => $t['families']], $targets['events'] ?? []),
			'url' => $this->url(),
			'subject' => self::SUBJECT,
			'body' => $open ? $this->body('{neu}') : '',
			'last' => json_decode($this->config->get('consent_terms_informed', 'null'), true),
		];
	}

	/** Where families can read the conditions. */
	private function url(): string {
		return $this->config->get('consent_terms_url') ?: $this->config->get('consent_terms_page');
	}

	private function body(string $summary): string {
		return sprintf(self::BODY, $summary, $this->url());
	}

	/** The change needs no email, for example because it only fixes a typo. */
	public function dismiss(): void {
		$this->config->set('consent_terms_notice', '');
	}

	/**
	 * Queue the emails. After an interruption, repeating this continues where it stopped.
	 * @return array{families: int, mails: int[]}
	 */
	public function send(string $summary, int $expected, int $changedAt, string $uid, ?string $userEmail, ?int $now = null): array {
		$now ??= time();
		if ($this->config->get('consent_terms_notice') !== 'open' || $changedAt !== (int)$this->config->get('consent_terms_changed_at', '0')) {
			throw new ApiException('The conditions of participation have changed or the families already know. Please reload the page.', 409);
		}
		$summary = MailText::setting($summary);
		if ($summary === '') {
			throw new ApiException('Please describe in a few words what has changed', 422);
		}
		if ($this->url() === '') {
			throw new ApiException('Families need a page where they can read the conditions of participation', 422);
		}
		$targets = $this->targets(date('Y-m-d', $now));
		// Of an interrupted attempt, some emails exist already. Then the number was confirmed before.
		$requests = array_map(static fn (array $t) => hash('sha256', 'terms|' . $changedAt . '|' . $t['event']->getId()), $targets['events']);
		$started = array_filter($requests, fn (string $r) => $this->mails->findByRequest($r) !== null) !== [];
		if ($targets['families'] === 0 || (!$started && $targets['families'] !== $expected)) {
			throw new ApiException('The registrations have changed. Please check the recipients again.', 409);
		}
		// Braces would be read as placeholders.
		$body = $this->body(strtr($summary, ['{' => '(', '}' => ')']));
		$ids = [];
		foreach ($targets['events'] as $i => $t) {
			$ids[] = $this->mail->create($t['event'], [
				'subject' => self::SUBJECT, 'body' => $body, 'audience' => EventMail::TO_SELECTED, 'registration_ids' => $t['ids'],
				'auto_later' => false, 'send_at' => null, 'request_id' => $requests[$i], 'expected' => $t['families'],
			], $uid, $userEmail, $now)->getId();
		}
		$this->config->set('consent_terms_informed', (string)json_encode(['at' => $now, 'families' => $targets['families']]));
		$this->dismiss();
		return ['families' => $targets['families'], 'mails' => $ids];
	}
}
