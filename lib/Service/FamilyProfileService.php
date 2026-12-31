<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCP\IConfig;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * The family page of the website: families see and correct their own data.
 *
 * There are no accounts. A code sent to the stored address opens the page for
 * one hour. The tokens are signed with the secret of this Nextcloud, which the
 * website does not know. So even a hacked website cannot fetch families on its
 * own: without the code from the mailbox it gets no data. Names, birthdates and the
 * email address, which is the key to the page, can only be changed by the team.
 */
class FamilyProfileService {
	public const CODE_TTL = 900;
	public const SESSION_TTL = 3600;
	/** How long past events stay visible. */
	private const PAST_DAYS = 365;
	/** Families may cancel on their own until the end of this day after registering. */
	public const CANCEL_DAYS = 14;
	private const TIMEZONE = 'Europe/Berlin';

	private const ADDRESS = ['street' => 255, 'house_number' => 30, 'zip' => 20, 'city' => 255];

	public function __construct(
		private FamilyService $families,
		private GuardianMapper $guardians,
		private ChildMapper $children,
		private RegistrationMapper $registrations,
		private EventMapper $events,
		private RegistrationApprovalService $approval,
		private IConfig $config,
		private AuditService $audit,
		private IMailer $mailer,
		private LoggerInterface $logger,
		private EventFolderService $folders,
	) {
	}

	/**
	 * Send a code if the address is known. The answer is always the same, so
	 * nobody learns who is registered here; a failed mail is only logged.
	 * @return array{challenge_token: string, expires_at: int}
	 */
	public function requestCode(string $email, ?int $now = null): array {
		$now ??= time();
		$email = self::email($email);
		$code = $this->families->newLookupCode();
		$body = ($now + self::CODE_TTL) . '.' . $this->mac('mail', $email) . '.' . $this->mac('code', $code);
		$known = $this->guardians->findAllByEmail($email);
		if ($known !== []) {
			$this->sendCode($known[0], $code);
		}
		return ['challenge_token' => $body . '.' . $this->mac('challenge', $body), 'expires_at' => $now + self::CODE_TTL];
	}

	/** @return array{session_token: string, expires_at: int} */
	public function open(string $email, string $challenge, string $code, ?int $now = null): array {
		$now ??= time();
		$email = self::email($email);
		$parts = $this->verified('challenge', $challenge, $now);
		$code = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', substr($code, 0, 64)));
		if ($parts === null || count($parts) !== 3
			|| !hash_equals($parts[1], $this->mac('mail', $email)) || !hash_equals($parts[2], $this->mac('code', $code))) {
			throw new ApiException('invalid or expired verification code', 403);
		}
		$ids = array_map(static fn (Guardian $g) => $g->getId(), $this->guardians->findAllByEmail($email));
		if ($ids === []) {
			throw new ApiException('invalid or expired verification code', 403);
		}
		foreach ($ids as $id) {
			$this->audit->diff('guardian', $id, null, ['_action' => 'profile_opened']);
		}
		$body = ($now + self::SESSION_TTL) . '.' . $parts[1] . '.' . implode('-', $ids);
		return ['session_token' => $body . '.' . $this->mac('session', $body), 'expires_at' => $now + self::SESSION_TTL];
	}

	/** @return array{families: list<array<string, mixed>>} */
	public function show(string $session, ?int $now = null): array {
		$now ??= time();
		return ['families' => array_map(fn (Guardian $g) => $this->familyRow($g, $now), $this->sessionFamilies($session, $now))];
	}

	/**
	 * Change one part: `contact`, `address`, `add_emergency_contact` or `remove_emergency_contact`,
	 * or cancel one registration with `cancel_registration`.
	 * @return array{families: list<array<string, mixed>>}
	 */
	public function update(string $session, array $change, ?int $now = null): array {
		$now ??= time();
		$g = null;
		foreach ($this->sessionFamilies($session, $now) as $candidate) {
			if (is_string($change['family'] ?? null) && hash_equals($this->ref($candidate), $change['family'])) {
				$g = $candidate;
			}
		}
		if ($g === null) {
			throw new ApiException('unknown family', 404);
		}
		// The team may have edited the family since the page was opened: nothing is overwritten unseen.
		if (!is_string($change['version'] ?? null) || !hash_equals($this->version($g), $change['version'])) {
			throw new ApiException('family changed meanwhile', 409);
		}
		if (is_string($change['cancel_registration'] ?? null)) {
			$this->cancelRegistration($g, $change['cancel_registration'], $now);
			return $this->show($session, $now);
		}
		$before = $g->jsonSerialize();
		if (is_array($change['contact'] ?? null)) {
			$this->changePhones($g, $change['contact'], $now);
		} elseif (is_array($change['address'] ?? null)) {
			foreach (self::ADDRESS as $k => $max) {
				$g->{'set' . str_replace('_', '', ucwords($k, '_'))}(self::text($change['address'][$k] ?? null, $k, $max));
			}
		} elseif (is_array($change['add_emergency_contact'] ?? null)) {
			$c = $change['add_emergency_contact'];
			$new = ['name' => self::text($c['name'] ?? null, 'name', 255), 'phone' => self::phone($c['phone'] ?? null)];
			if (count($g->emergencyContacts()) >= FamilyService::MAX_EMERGENCY_CONTACTS) {
				throw new ApiException('too many emergency contacts', 422);
			}
			$g->applyEmergencyContacts(FamilyService::mergeEmergencyContacts($g->emergencyContacts(), [$new])['contacts']);
		} elseif (is_string($change['remove_emergency_contact'] ?? null)) {
			$kept = array_values(array_filter($g->emergencyContacts(),
				fn (array $c) => !hash_equals($this->families->emergencyContactRef($g->getId(), $c), $change['remove_emergency_contact'])));
			if ($kept === []) {
				throw new ApiException('last emergency contact', 422);
			}
			$g->applyEmergencyContacts($kept);
		} else {
			throw new ApiException('Invalid sync payload', 400);
		}
		if ($g->jsonSerialize() !== $before) {
			$g->setUpdatedAt($now);
			$this->guardians->update($g);
			$this->audit->diff('guardian', $g->getId(), $before, $g->jsonSerialize());
		}
		return $this->show($session, $now);
	}

	private function cancelRegistration(Guardian $g, string $ref, int $now): void {
		foreach ($this->registrations->findForGuardian($g->getId()) as $r) {
			if (!hash_equals($this->registrationRef($r), $ref)) {
				continue;
			}
			if ($r->getStatus() === 'cancelled') {
				return; // Sent twice.
			}
			$event = $this->event($r);
			if ($event === null || !$this->canCancel($r, $event, $now)) {
				throw new ApiException('cancellation period over', 422);
			}
			$before = $r->jsonSerialize();
			$r = $this->approval->cancel($r, $now);
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'cancelled_by_family'] + $r->jsonSerialize());
			return;
		}
		throw new ApiException('unknown registration', 404);
	}

	/** The day of registering does not count, the last day counts until midnight. */
	private function canCancel(Registration $r, Event $event, int $now): bool {
		return $r->getStatus() !== 'cancelled' && self::today($now) < $event->getStartDate() && self::today($now) <= self::cancelUntil($r);
	}

	private static function cancelUntil(Registration $r): string {
		return (new \DateTimeImmutable('@' . $r->getCreatedAt()))->setTimezone(new \DateTimeZone(self::TIMEZONE))
			->modify('+' . self::CANCEL_DAYS . ' days')->format('Y-m-d');
	}

	private static function today(int $now): string {
		return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('Y-m-d');
	}

	/** The old number also disappears where it was copied to: own emergency contact and open registrations. */
	private function changePhones(Guardian $g, array $d, int $now): void {
		$old = array_filter([(string)$g->getMobile(), (string)$g->getPhone()], static fn (string $p) => $p !== '');
		$mobile = self::phone($d['mobile'] ?? null);
		$phone = trim((string)(is_scalar($d['phone'] ?? null) ? $d['phone'] : '')) === '' ? null : self::phone($d['phone']);
		$g->setMobile($mobile);
		$g->setPhone($phone);
		$gone = array_diff($old, [$mobile, (string)$phone]);
		if ($gone === []) {
			return;
		}
		$own = FamilyService::normalizeName($g->getName(), '');
		$g->applyEmergencyContacts(FamilyService::mergeEmergencyContacts(array_map(
			static fn (array $c) => in_array($c['phone'], $gone, true) && FamilyService::normalizeName($c['name'], '') === $own
				? ['name' => $c['name'], 'phone' => $mobile] : $c,
			$g->emergencyContacts()
		), [])['contacts']);
		foreach ($this->registrations->findForGuardian($g->getId()) as $r) {
			$event = in_array((string)$r->getPhone(), $gone, true) ? $this->event($r) : null;
			if ($event !== null && self::lastDay($event) >= date('Y-m-d', $now)) {
				$r->setPhone($mobile);
				$this->registrations->update($r);
			}
		}
	}

	private function familyRow(Guardian $g, int $now): array {
		$regs = [];
		foreach ($this->registrations->findForGuardian($g->getId()) as $r) {
			$row = $this->registrationRow($r, $now);
			if ($row !== null) {
				$regs[(int)$r->getChildId()][] = $row;
			}
		}
		$children = [];
		foreach ($this->children->findForGuardian($g->getId()) as $c) {
			if ($c->getLinkState() !== Child::LINK_CONFIRMED) {
				continue;
			}
			$own = $regs[$c->getId()] ?? [];
			usort($own, static fn (array $a, array $b) => strcmp($a['start_date'], $b['start_date']));
			$children[] = [
				'first_name' => $c->getFirstName(),
				'last_name' => $c->getLastName(),
				'birthdate' => $c->getBirthdate(),
				'registrations' => $own,
			];
		}
		return [
			'ref' => $this->ref($g),
			'version' => $this->version($g),
			'name' => $g->getName(),
			'email' => (string)$g->getEmail(),
			'mobile' => (string)$g->getMobile(),
			'phone' => (string)$g->getPhone(),
			'street' => (string)$g->getStreet(),
			'house_number' => (string)$g->getHouseNumber(),
			'zip' => (string)$g->getZip(),
			'city' => (string)$g->getCity(),
			'emergency_contacts' => $this->families->contactHints($g),
			'children' => $children,
		];
	}

	/** Answers to the questions of the form stay out: they may be about health. */
	private function registrationRow(Registration $r, int $now): ?array {
		$event = $this->event($r);
		$over = $event !== null && self::lastDay($event) < date('Y-m-d', $now);
		if ($event === null || self::lastDay($event) < date('Y-m-d', $now - self::PAST_DAYS * 86400) || ($over && $r->getStatus() !== 'active')) {
			return null;
		}
		$waitlisted = $r->getStatus() === RegistrationApprovalService::WAITLISTED;
		$active = $r->getStatus() === 'active';
		return [
			'ref' => $this->registrationRef($r),
			'id' => (string)$r->getRemoteRegId(),
			'title' => $event->getTitle(),
			'start_date' => $event->getStartDate(),
			'end_date' => $event->getEndDate(),
			'location' => $event->getLocation(),
			'status' => $waitlisted ? 'pending' : $r->getStatus(),
			'waitlisted' => $waitlisted,
			'declined' => $r->getStatus() === 'cancelled' && $r->getDeclined() === 1,
			'can_cancel' => $this->canCancel($r, $event, $now),
			'cancel_until' => self::cancelUntil($r),
			'price' => round(RegistrationApprovalService::price($event, $r), 2),
			'payment_state' => $active ? $r->getPaymentState() : null,
			'payment_ref' => $active ? $r->getPaymentRef() : null,
			'photo_upload' => $active ? $this->folders->linkUrl($event, EventFolderService::UPLOAD) : null,
			'photo_view' => $active ? $this->folders->linkUrl($event, EventFolderService::VIEW) : null,
		];
	}

	private function event(Registration $r): ?Event {
		try {
			return $this->events->find($r->getEventId());
		} catch (\Throwable) {
			return null;
		}
	}

	private static function lastDay(Event $e): string {
		return max($e->getStartDate(), (string)$e->getEndDate());
	}

	/** @return non-empty-list<Guardian> families of this session that still have the confirmed address */
	private function sessionFamilies(string $session, int $now): array {
		$parts = $this->verified('session', $session, $now);
		$out = [];
		foreach ($parts === null || count($parts) !== 3 ? [] : $this->guardians->findByIds(array_map('intval', explode('-', $parts[2]))) as $g) {
			if (hash_equals($parts[1], $this->mac('mail', self::normalized((string)$g->getEmail())))) {
				$out[] = $g;
			}
		}
		if ($out === []) {
			throw new ApiException('invalid or expired profile session', 403);
		}
		usort($out, static fn (Guardian $a, Guardian $b) => $a->getId() <=> $b->getId());
		return $out;
	}

	/** @return ?list<string> the signed parts of a token, the first one is the expiry */
	private function verified(string $context, string $token, int $now): ?array {
		if (strlen($token) > 4096) {
			return null;
		}
		$parts = explode('.', $token);
		$sig = (string)array_pop($parts);
		if ($parts === [] || !hash_equals($this->mac($context, implode('.', $parts)), $sig) || (int)$parts[0] < $now) {
			return null;
		}
		return $parts;
	}

	private function mac(string $context, string $body): string {
		$secret = $this->config->getSystemValueString('secret');
		if ($secret === '') {
			throw new ApiException('not configured', 503);
		}
		return hash_hmac('sha256', 'lrprofile.v1.' . $context . '|' . $body, $secret);
	}

	private function ref(Guardian $g): string {
		return substr($this->mac('family', (string)$g->getId()), 0, 32);
	}

	private function registrationRef(Registration $r): string {
		return substr($this->mac('registration', (string)$r->getId()), 0, 32);
	}

	private function version(Guardian $g): string {
		return substr($this->mac('version', (string)json_encode([
			$g->getMobile(), $g->getPhone(), $g->getStreet(), $g->getHouseNumber(), $g->getZip(), $g->getCity(), $g->emergencyContacts(),
		], JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
	}

	private static function normalized(string $email): string {
		return mb_strtolower(trim($email), 'UTF-8');
	}

	private static function email(string $email): string {
		$email = self::normalized($email);
		if (strlen($email) > 320 || !filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
			throw new ApiException('invalid email', 422);
		}
		return $email;
	}

	private static function text(mixed $v, string $field, int $max): string {
		$v = is_string($v) && mb_check_encoding($v, 'UTF-8') ? trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', $v)) : '';
		if ($v === '' || mb_strlen($v) > $max) {
			throw new ApiException('invalid ' . $field, 422);
		}
		return $v;
	}

	private static function phone(mixed $v): string {
		$v = self::text($v, 'phone', 100);
		if (!preg_match('/^\+?[0-9 ()\/.\-]+$/D', $v) || strlen((string)preg_replace('/\D/', '', $v)) < 5) {
			throw new ApiException('invalid phone', 422);
		}
		return $v;
	}

	private function sendCode(Guardian $g, string $code): void {
		try {
			$msg = $this->mailer->createMessage();
			$msg->setTo([(string)$g->getEmail() => $g->getName()]);
			$msg->setSubject('Dein Code für eure Familiendaten');
			$msg->setPlainBody(
				"Hallo,\n\n"
				. "mit diesem Code kannst du auf unserer Website eure Daten ansehen und ändern:\n\n"
				. $code . "\n\n"
				. 'Er gilt ' . intdiv(self::CODE_TTL, 60) . " Minuten und nur in dem Browser, in dem du ihn angefordert hast.\n\n"
				. "Gib den Code nicht weiter, auch nicht an uns. Wir fragen nie danach.\n"
				. "Du hast keinen Code angefordert? Dann ignoriere diese E-Mail. Ohne den Code sieht niemand eure Daten.\n"
				. $this->families->mailFooter()
			);
			if ($this->mailer->send($msg) !== []) {
				throw new \RuntimeException('recipient rejected');
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde Veranstaltungen: profile code mail failed: ' . get_class($e));
		}
	}
}
