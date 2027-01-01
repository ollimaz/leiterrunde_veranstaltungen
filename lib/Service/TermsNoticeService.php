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
 * Tells families that the conditions of participation or the privacy notice have
 * changed. Only after the team confirms it, so that fixing a typo does not write
 * to everybody.
 *
 * The conditions concern families with a coming event, the privacy notice
 * everybody whose registration is still stored. Each family gets one email, for
 * its first coming event, otherwise for its latest one. The emails are ordinary
 * messages of these events, so sending again, stopping and the list of recipients
 * work as usual.
 */
class TermsNoticeService {
	public const TERMS = 'terms';
	public const PRIVACY = 'privacy';
	private const SUBJECT = [
		self::TERMS => 'Unsere Teilnahmebedingungen haben sich geändert',
		self::PRIVACY => 'Unsere Datenschutzhinweise haben sich geändert',
	];
	private const BODY = [
		self::TERMS => "Hallo {eltern},\n\nwir haben unsere Teilnahmebedingungen geändert. Weil {kind} bei uns angemeldet ist, sagen wir euch Bescheid.\n\nDas hat sich geändert:\n%s\n\nDie vollständigen Teilnahmebedingungen stehen hier:\n%s\n\nIhr seid nicht einverstanden oder habt Fragen? Dann antwortet einfach auf diese E-Mail.\n\nViele Grüße\n{absender}",
		self::PRIVACY => "Hallo {eltern},\n\nwir haben unsere Datenschutzhinweise geändert. Weil wir Angaben aus der Anmeldung von {kind} gespeichert haben, sagen wir euch Bescheid.\n\nDas hat sich geändert:\n%s\n\nDie vollständigen Datenschutzhinweise stehen hier:\n%s\n\nIhr seid nicht einverstanden oder habt Fragen? Dann antwortet einfach auf diese E-Mail.\n\nViele Grüße\n{absender}",
	];

	public function __construct(
		private ConsentService $consents,
		private ModuleConfigService $config,
		private EventMapper $events,
		private EventMailMapper $mails,
		private EventMailService $mail,
	) {
	}

	/**
	 * Registrations to write to, each family only with one event.
	 * @return array{events: list<array{event: Event, ids: int[], families: int}>, families: int, no_email: int}
	 */
	private function targets(string $kind, string $today): array {
		$over = static fn (Event $e): bool => (string)($e->getEndDate() ?: $e->getStartDate()) < $today;
		$all = $this->events->findAll();
		$events = array_filter($all, static fn (Event $e) => $e->getStatus() !== 'cancelled' && !$over($e)
			&& ($kind === self::PRIVACY || (string)$e->getTermsUrl() === ''));
		usort($events, static fn (Event $a, Event $b) => [$a->getStartDate(), $a->getId()] <=> [$b->getStartDate(), $b->getId()]);
		if ($kind === self::PRIVACY) {
			$rest = [...array_filter($all, static fn (Event $e) => $e->getStatus() === 'cancelled' || $over($e)), ...$this->events->findArchived()];
			usort($rest, static fn (Event $a, Event $b) => [$b->getStartDate(), $b->getId()] <=> [$a->getStartDate(), $a->getId()]);
			$events = [...$events, ...$rest];
		}
		$out = [];
		$known = [];
		$noEmail = 0;
		foreach ($events as $event) {
			$ids = [];
			$here = [];
			foreach ($this->mail->candidates($event) as $c) {
				if ($kind === self::PRIVACY ? $this->consents->sawCurrentPrivacy($c['registration']) : $this->consents->sawCurrentTerms($c['registration'])) {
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
	public function state(string $kind, ?int $now = null): array {
		$changed = (int)$this->config->get('consent_' . $kind . '_changed_at', '0');
		$open = $this->config->get('consent_' . $kind . '_notice') === 'open';
		$targets = $open ? $this->targets($kind, date('Y-m-d', $now ?? time())) : null;
		return [
			'open' => $open,
			'changed_at' => $changed,
			'families' => $targets['families'] ?? 0,
			'no_email' => $targets['no_email'] ?? 0,
			'events' => array_map(static fn (array $t) => ['title' => $t['event']->getTitle(), 'families' => $t['families']], $targets['events'] ?? []),
			'url' => $this->url($kind),
			'subject' => self::SUBJECT[$kind],
			'body' => $open ? $this->body($kind, '{neu}') : '',
			'last' => json_decode($this->config->get('consent_' . $kind . '_informed', 'null'), true),
		];
	}

	/** Where families can read the text. */
	private function url(string $kind): string {
		return $this->config->get('consent_' . $kind . '_url') ?: $this->config->get('consent_' . $kind . '_page');
	}

	private function body(string $kind, string $summary): string {
		return sprintf(self::BODY[$kind], $summary, $this->url($kind));
	}

	/** The change needs no email, for example because it only fixes a typo. */
	public function dismiss(string $kind): void {
		$this->config->set('consent_' . $kind . '_notice', '');
	}

	/**
	 * Queue the emails. After an interruption, repeating this continues where it stopped.
	 * @return array{families: int, mails: int[]}
	 */
	public function send(string $kind, string $summary, int $expected, int $changedAt, string $uid, ?string $userEmail, ?int $now = null): array {
		$now ??= time();
		if ($this->config->get('consent_' . $kind . '_notice') !== 'open' || $changedAt !== (int)$this->config->get('consent_' . $kind . '_changed_at', '0')) {
			throw new ApiException('The text has changed or the families already know. Please reload the page.', 409);
		}
		$summary = MailText::setting($summary);
		if ($summary === '') {
			throw new ApiException('Please describe in a few words what has changed', 422);
		}
		if ($this->url($kind) === '') {
			throw new ApiException('Families need a page where they can read the text', 422);
		}
		$targets = $this->targets($kind, date('Y-m-d', $now));
		// Of an interrupted attempt, some emails exist already. Then the number was confirmed before.
		$requests = array_map(static fn (array $t) => hash('sha256', $kind . '|' . $changedAt . '|' . $t['event']->getId()), $targets['events']);
		$started = array_filter($requests, fn (string $r) => $this->mails->findByRequest($r) !== null) !== [];
		if ($targets['families'] === 0 || (!$started && $targets['families'] !== $expected)) {
			throw new ApiException('The registrations have changed. Please check the recipients again.', 409);
		}
		// Braces would be read as placeholders.
		$body = $this->body($kind, strtr($summary, ['{' => '(', '}' => ')']));
		$ids = [];
		foreach ($targets['events'] as $i => $t) {
			$ids[] = $this->mail->create($t['event'], [
				'subject' => self::SUBJECT[$kind], 'body' => $body, 'audience' => EventMail::TO_SELECTED, 'registration_ids' => $t['ids'],
				'auto_later' => false, 'send_at' => null, 'request_id' => $requests[$i], 'expected' => $t['families'],
			], $uid, $userEmail, $now)->getId();
		}
		$this->config->set('consent_' . $kind . '_informed', (string)json_encode(['at' => $now, 'families' => $targets['families']]));
		$this->dismiss($kind);
		return ['families' => $targets['families'], 'mails' => $ids];
	}
}
