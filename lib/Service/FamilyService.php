<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Db\ChangeLog;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCP\IConfig;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Familien-Datenbank: Sorgeberechtigte + Kinder, datensparsamer Lookup
 * (Name+Geburtsdatum → E-Mail-Code-Challenge + signiertes Token) und
 * Aufbewahrung/Löschung (Einwilligung oder feste Frist).
 */
class FamilyService {
	public const LOOKUP_TOKEN_TTL = 7200;
	public const LOOKUP_CHALLENGE_TTL = 1800;
	public const MERGE_TOKEN_TTL = 14 * 86400;
	public const PENDING_LINK_DAYS = 30;
	public const ANONYMIZED_NAME = '(gelöscht)';
	public const MAX_EMERGENCY_CONTACTS = 10;

	private const GUARDIAN_FIELD_LENGTHS = [
		'name' => 255,
		'email' => 320,
		'phone' => 100,
		'mobile' => 100,
		'street' => 255,
		'house_number' => 30,
		'zip' => 20,
		'city' => 255,
		'emergency_name' => 255,
		'emergency_phone' => 100,
	];

	public function __construct(
		private GuardianMapper $guardianMapper,
		private ChildMapper $childMapper,
		private RegistrationMapper $regMapper,
		private PresaleAccessMapper $presaleAccessMapper,
		private MembershipVerificationMapper $membershipMapper,
		private ModuleConfigService $moduleConfig,
		private SettingsService $settings,
		private AuditService $audit,
		private IMailer $mailer,
		private LoggerInterface $logger,
		private IConfig $config,
		private ChangeLog $changeLog,
	) {
	}

	public static function normalizeName(string $first, string $last): string {
		$s = mb_strtolower(trim($first . ' ' . $last), 'UTF-8');
		$s = strtr($s, [
			'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
			'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
			'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
			'í' => 'i', 'ì' => 'i', 'î' => 'i',
			'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o',
			'ú' => 'u', 'ù' => 'u', 'û' => 'u',
			'ç' => 'c', 'ñ' => 'n',
		]);
		return (string)preg_replace('/[^a-z0-9]+/', '', $s);
	}

	/** Standardname einer Familie: „Familie {Nachname des Kindes}“. */
	public static function defaultFamilyName(string $lastName): ?string {
		$lastName = trim($lastName);
		return $lastName === '' ? null : mb_substr('Familie ' . $lastName, 0, 255);
	}

	/**
	 * Notfallkontakte aus der Familienansicht prüfen; leere Zeilen entfallen.
	 * @return list<array{name: string, phone: string}>
	 */
	public static function normalizeEmergencyContacts(array $contacts): array {
		$out = [];
		foreach ($contacts as $c) {
			if (!is_array($c)) {
				throw new ApiException('invalid emergency_contacts', 422);
			}
			$name = self::boundedString($c['name'] ?? '', 'emergency_contacts.name', self::GUARDIAN_FIELD_LENGTHS['emergency_name']);
			$phone = self::boundedString($c['phone'] ?? '', 'emergency_contacts.phone', self::GUARDIAN_FIELD_LENGTHS['emergency_phone']);
			if ($name !== '' || $phone !== '') {
				$out[] = ['name' => $name, 'phone' => $phone];
			}
		}
		if (count($out) > self::MAX_EMERGENCY_CONTACTS) {
			throw new ApiException('too many emergency contacts', 422);
		}
		return $out;
	}

	/**
	 * Notfallkontakte zweier Familien zusammenführen: die bestehenden bleiben in ihrer Reihenfolge vorn, neue werden
	 * angehängt. Leere und bereits vorhandene Kontakte entfallen, ebenso alles über MAX_EMERGENCY_CONTACTS.
	 * @param list<array{name: string, phone: string}> $existing
	 * @param list<array{name: string, phone: string}> $additional
	 * @return array{contacts: list<array{name: string, phone: string}>, dropped: int} dropped: wegen der Obergrenze entfallen
	 */
	public static function mergeEmergencyContacts(array $existing, array $additional): array {
		$contacts = [];
		$seen = [];
		foreach ($existing as $c) {
			if (trim($c['name']) !== '' || trim($c['phone']) !== '') {
				$contacts[] = $c;
				$seen[self::emergencyContactKey($c)] = true;
			}
		}
		$dropped = 0;
		foreach ($additional as $c) {
			$key = self::emergencyContactKey($c);
			if ((trim($c['name']) === '' && trim($c['phone']) === '') || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			if (count($contacts) >= self::MAX_EMERGENCY_CONTACTS) {
				$dropped++;
				continue;
			}
			$contacts[] = $c;
		}
		return ['contacts' => $contacts, 'dropped' => $dropped];
	}

	/** Vergleichsschlüssel: Name ohne Groß-/Kleinschreibung, Telefon nur Ziffern; +49, 0049 und 0 gelten als gleich. */
	private static function emergencyContactKey(array $c): string {
		$phone = (string)preg_replace('/[^0-9]/', '', $c['phone']);
		if (preg_match('/^[^0-9]*\+/', $c['phone'])) {
			$phone = '00' . $phone;
		}
		if (str_starts_with($phone, '0049')) {
			$phone = '0' . ltrim(substr($phone, 4), '0'); // auch „+49 (0)170 …“
		}
		if ($phone === '') {
			$phone = mb_strtolower(trim($c['phone']), 'UTF-8');
		}
		return mb_strtolower(trim($c['name']), 'UTF-8') . "\n" . $phone;
	}

	public static function maskEmail(?string $email): ?string {
		if ($email === null || !str_contains($email, '@')) {
			return null;
		}
		[$local, $domain] = explode('@', $email, 2);
		$parts = explode('.', $domain);
		$tld = count($parts) > 1 ? '.' . end($parts) : '';
		return mb_substr($local, 0, 1) . '***@' . mb_substr($domain, 0, 1) . '***' . $tld;
	}

	public static function maskPhone(?string $phone): ?string {
		if ($phone === null || $phone === '') {
			return null;
		}
		return preg_replace('/\d(?=\D*\d\D*\d)/', '*', $phone) ?? null;
	}

	/** Nur die letzten beiden Ziffern, ohne die Länge der Nummer zu verraten. */
	private static function phoneHint(string $phone): string {
		$digits = (string)preg_replace('/\D/', '', $phone);
		return '**' . (strlen($digits) >= 5 ? substr($digits, -2) : '');
	}

	public function emergencyContactRef(int $guardianId, array $contact): string {
		return substr($this->mac('lrcontact.v1', $guardianId . '|' . self::emergencyContactKey($contact)), 0, 32);
	}

	/**
	 * Gespeicherte Notfallkontakte für das Formular, nur nach bestätigtem Code. Die Nummer bleibt hier:
	 * Das Formular bekommt eine Kennung und schickt sie zurück, wenn der Kontakt bleiben oder wegfallen soll.
	 * @return list<array{ref: string, name: string, masked_phone: string}>
	 */
	public function emergencyContactHints(int $guardianId): array {
		return $this->contactHints($this->guardianMapper->find($guardianId));
	}

	/** @return list<array{ref: string, name: string, masked_phone: string}> */
	public function contactHints(Guardian $g): array {
		return array_map(fn (array $c) => [
			'ref' => $this->emergencyContactRef($g->getId(), $c),
			'name' => $c['name'],
			'masked_phone' => self::phoneHint($c['phone']),
		], $g->emergencyContacts());
	}

	/** Signs tokens that only Nextcloud issues and checks. */
	private function mac(string $context, string $body): string {
		$secret = $this->config->getSystemValueString('secret');
		if ($secret === '') {
			throw new ApiException('not configured', 503);
		}
		return hash_hmac('sha256', $context . '|' . $body, $secret);
	}

	public function issueLookupToken(int $childId, int $guardianId, ?int $now = null): string {
		$now ??= time();
		$body = ($now + self::LOOKUP_TOKEN_TTL) . '|' . $childId . '|' . $guardianId;
		return str_replace('|', '.', $body) . '.' . $this->mac('lrlookup.v1', $body);
	}

	/** @return ?array{child_id: int, guardian_id: int} */
	public function verifyLookupToken(string $token, ?int $now = null): ?array {
		return $this->verifyToken($token, 'lrlookup.v1', 3, $now);
	}

	public function issueLookupChallenge(int $childId, int $guardianId, string $code, ?int $now = null): string {
		$now ??= time();
		$codeHash = $this->lookupCodeHash($code);
		$body = ($now + self::LOOKUP_CHALLENGE_TTL) . '|' . $childId . '|' . $guardianId . '|' . $codeHash;
		return str_replace('|', '.', $body) . '.' . $this->mac('lrlookupchallenge.v1', $body);
	}

	/** @return ?array{child_id: int, guardian_id: int} */
	public function verifyLookupChallenge(string $token, string $code, ?int $now = null): ?array {
		$now ??= time();
		if (strlen($token) > 512 || strlen($code) > 64) {
			return null;
		}
		$parts = explode('.', trim($token));
		if (count($parts) !== 5) {
			return null;
		}
		[$expires, $childId, $guardianId, $codeHash, $sig] = $parts;
		if (!ctype_digit($expires) || !ctype_digit($childId) || !ctype_digit($guardianId) || !preg_match('/^[0-9a-f]{64}$/', $codeHash)) {
			return null;
		}
		$body = $expires . '|' . $childId . '|' . $guardianId . '|' . $codeHash;
		if (!hash_equals($this->mac('lrlookupchallenge.v1', $body), $sig) || (int)$expires < $now) {
			return null;
		}
		if (!hash_equals($codeHash, $this->lookupCodeHash($code))) {
			return null;
		}
		$ids = ['child_id' => (int)$childId, 'guardian_id' => (int)$guardianId];
		$this->audit->diff('child', $ids['child_id'], null, ['_action' => 'lookup_verified']);
		return $ids;
	}

	public function newLookupCode(): string {
		$alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
		$out = '';
		for ($i = 0; $i < 8; $i++) {
			$out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
		}
		return $out;
	}

	private function lookupCodeHash(string $code): string {
		$normalized = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code));
		return $this->mac('lrlookupcode.v1', $normalized);
	}

	public function issueMergeToken(int $childId, int $provisionalGid, int $existingGid, ?int $now = null): string {
		$now ??= time();
		$body = ($now + self::MERGE_TOKEN_TTL) . '|' . $childId . '|' . $provisionalGid . '|' . $existingGid;
		return str_replace('|', '.', $body) . '.' . $this->mac('lrmerge.v1', $body);
	}

	/** @return ?array{child_id: int, provisional_guardian_id: int, existing_guardian_id: int} */
	public function verifyMergeToken(string $token, ?int $now = null): ?array {
		$r = $this->verifyToken($token, 'lrmerge.v1', 4, $now);
		if ($r === null) {
			return null;
		}
		return ['child_id' => $r['child_id'], 'provisional_guardian_id' => $r['guardian_id'], 'existing_guardian_id' => $r['extra_id']];
	}

	private function verifyToken(string $token, string $context, int $numNumericParts, ?int $now): ?array {
		$now ??= time();
		if (strlen($token) > 512) {
			return null;
		}
		$parts = explode('.', trim($token));
		if (count($parts) !== $numNumericParts + 1) {
			return null;
		}
		$sig = array_pop($parts);
		foreach ($parts as $p) {
			if (!ctype_digit($p)) {
				return null;
			}
		}
		$body = implode('|', $parts);
		if (!hash_equals($this->mac($context, $body), $sig)) {
			return null;
		}
		if ((int)$parts[0] < $now) {
			return null;
		}
		$out = ['child_id' => (int)$parts[1], 'guardian_id' => (int)$parts[2]];
		if ($numNumericParts === 4) {
			$out['extra_id'] = (int)$parts[3];
		}
		return $out;
	}

	/**
	 * Datensparsamer Lookup: nur bestätigte Kinder von Familien mit
	 * Speicher-Einwilligung; Antwort enthält ausschließlich maskierte Daten.
	 * @return array{found: string|bool, masked_email?: ?string, masked_phone?: ?string, challenge_token?: string, expires_at?: int}
	 */
	public function lookup(string $firstName, string $lastName, string $birthdate): array {
		$firstName = trim($firstName);
		$lastName = trim($lastName);
		$birthdate = trim($birthdate);
		if ($firstName === '' || $lastName === '' || mb_strlen($firstName) > 255 || mb_strlen($lastName) > 255
			|| !self::isValidDate($birthdate)) {
			throw new ApiException('invalid lookup input', 422);
		}
		$matches = $this->childMapper->findByLookup(self::normalizeName($firstName, $lastName), $birthdate);
		$hits = [];
		foreach ($matches as $child) {
			if ($child->getLinkState() !== Child::LINK_CONFIRMED) {
				continue;
			}
			try {
				$guardian = $this->guardianMapper->find($child->getGuardianId());
			} catch (\Throwable) {
				continue;
			}
			if (!$guardian->getConsent()) {
				continue;
			}
			$hits[$guardian->getId()] = [$child, $guardian];
		}
		if ($hits === []) {
			return ['found' => false];
		}
		if (count($hits) > 1) {
			return ['found' => 'ambiguous'];
		}
		[$child, $guardian] = reset($hits);
		$email = $guardian->getEmail();
		if ($email === null || $email === '') {
			return ['found' => false];
		}
		$now = time();
		$code = $this->newLookupCode();
		$challengeToken = $this->issueLookupChallenge($child->getId(), $guardian->getId(), $code, $now);
		$this->sendLookupChallenge($guardian, $child, $code);
		$this->audit->diff('child', $child->getId(), null, ['_action' => 'lookup_hit']);
		return [
			'found' => true,
			'masked_email' => self::maskEmail($guardian->getEmail()),
			'masked_phone' => self::maskPhone($guardian->getMobile() ?? $guardian->getPhone()),
			'challenge_token' => $challengeToken,
			'expires_at' => $now + self::LOOKUP_CHALLENGE_TTL,
		];
	}

	/** For the end of an email to a family. */
	public function mailFooter(): string {
		return "\n--\n" . ($this->moduleConfig->get('mail_footer') ?: MailText::FOOTER) . "\n";
	}

	private function sendLookupChallenge(Guardian $guardian, Child $child, string $code): void {
		$email = $guardian->getEmail();
		if ($email === null || $email === '') {
			throw new ApiException('verification email unavailable', 422);
		}
		try {
			$msg = $this->mailer->createMessage();
			$msg->setTo([$email => $guardian->getName()]);
			$msg->setSubject('[Leiterrunde] Bestätigungscode für die Anmeldung');
			$msg->setPlainBody(
				"Hallo " . $guardian->getName() . ",\n\n"
				. "für die Anmeldung von " . $child->getFirstName() . " wurde ein Bestätigungscode angefordert.\n\n"
				. "Code: " . $code . "\n\n"
				. "Der Code ist 30 Minuten gültig. Falls Sie diese Anmeldung nicht angefordert haben, können Sie diese E-Mail ignorieren.\n"
				. $this->mailFooter()
			);
			$failed = $this->mailer->send($msg);
			if ($failed !== []) {
				throw new \RuntimeException('recipient rejected');
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde Veranstaltungen: lookup verification mail failed: ' . $e->getMessage());
			throw new ApiException('verification email could not be sent', 503);
		}
	}

	/**
	 * Familienzuordnung bei eingehender Registrierung.
	 * Token-Treffer → bestehende Datensätze + Guardian-Aktualisierung.
	 * Weiteres Kind einer gemeinsamen Buchung ($bookingGuardianId) → gleiche Familie.
	 * Gleiche E-Mail, gleicher Nachname, gleiche Adresse → bestehende Familie.
	 * Sonst → neuer Guardian + Kind; E-Mail-Kollision liefert merge_token.
	 * @return array{child: ?Child, guardian: ?Guardian, email_match: bool, merge_token: ?string}
	 */
	public function resolveFamily(array $reg, ?string $eventEnd, int $now, ?int $bookingGuardianId = null): array {
		$token = isset($reg['lookup_token']) ? trim((string)$reg['lookup_token']) : '';
		if ($token !== '') {
			$ids = $this->verifyLookupToken($token, $now);
			if ($ids === null) {
				throw new ApiException('invalid lookup token', 422);
			}
			try {
				$child = $this->childMapper->find($ids['child_id']);
				$guardian = $this->guardianMapper->find($ids['guardian_id']);
			} catch (\Throwable) {
				throw new ApiException('lookup token references unknown family', 422);
			}
			if ($child->getGuardianId() !== $guardian->getId()) {
				throw new ApiException('lookup token mismatch', 422);
			}
			// The team changes the email address of a family in Nextcloud.
			$guardianData = $reg['guardian'] ?? [];
			unset($guardianData['email']);
			$this->applyGuardianData($guardian, $guardianData, $now);
			if (!empty($reg['consent'])) {
				$guardian->setConsent(true);
			}
			$this->touchUsage($guardian, $child, $now);
			$this->guardianMapper->update($guardian);
			$child->setUpdatedAt($now);
			$this->childMapper->update($child);
			return ['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null];
		}

		$childData = is_array($reg['child'] ?? null) ? $reg['child'] : null;
		$guardianData = is_array($reg['guardian'] ?? null) ? $reg['guardian'] : null;
		if ($childData === null && $guardianData === null) {
			return ['child' => null, 'guardian' => null, 'email_match' => false, 'merge_token' => null];
		}
		if ($childData === null || $guardianData === null) {
			throw new ApiException('child and guardian must be sent together', 422);
		}

		if ($bookingGuardianId !== null) {
			try {
				$guardian = $this->guardianMapper->find($bookingGuardianId);
			} catch (\Throwable) {
				$guardian = null;
			}
			if ($guardian !== null) {
				$child = $this->findChildOf($guardian, $childData);
				if ($child === null) {
					$child = $this->createChild($childData, $guardian, $eventEnd, $now, !empty($reg['consent']));
					$this->audit->diff('child', $child->getId(), null, ['_action' => 'created']);
				}
				return ['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null];
			}
		}

		$form = new Guardian();
		$this->applyGuardianData($form, $guardianData, $now);
		$match = $this->matchFamily($form, $childData, !empty($reg['consent']), $eventEnd, $now);
		if ($match !== null) {
			// Ohne Code ergänzt die Anmeldung die Familie nur, sie überschreibt nichts.
			[$guardian, $child] = $match;
			$before = $guardian->jsonSerialize();
			$this->absorbContact($guardian, $form);
			$guardian->setUpdatedAt($now);
			if ($child === null) {
				$child = $this->createChild($childData, $guardian, $eventEnd, $now);
				$this->audit->diff('child', $child->getId(), null, ['_action' => 'created']);
			}
			$this->touchUsage($guardian, $child, $now);
			$this->guardianMapper->update($guardian);
			$this->childMapper->update($child);
			$this->audit->diff('guardian', $guardian->getId(), $before, $guardian->jsonSerialize());
			return ['child' => $child, 'guardian' => $guardian, 'email_match' => false, 'merge_token' => null];
		}

		$guardian = $this->createGuardian($guardianData, $childData, $reg, $now);
		$child = $this->createChild($childData, $guardian, $eventEnd, $now);
		$this->audit->diff('guardian', $guardian->getId(), null, ['_action' => 'created']);
		$this->audit->diff('child', $child->getId(), null, ['_action' => 'created']);

		$emailMatch = false;
		$mergeToken = null;
		$email = $guardian->getEmail();
		if ($email !== null) {
			$existing = $this->guardianMapper->findByEmail($email);
			if ($existing !== null && $existing->getId() !== $guardian->getId()) {
				$emailMatch = true;
				$mergeToken = $this->issueMergeToken($child->getId(), $guardian->getId(), $existing->getId(), $now);
			}
		}
		return ['child' => $child, 'guardian' => $guardian, 'email_match' => $emailMatch, 'merge_token' => $mergeToken];
	}

	/** Kind einer Familie anhand von Name und Geburtsdatum. */
	private function findChildOf(Guardian $guardian, array $d): ?Child {
		$norm = self::normalizeName((string)($d['first_name'] ?? ''), (string)($d['last_name'] ?? ''));
		foreach ($this->childMapper->findForGuardian($guardian->getId()) as $c) {
			if ($c->getNameNorm() === $norm && $c->getBirthdate() === ($d['birthdate'] ?? null)) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Angemeldetes Kind, ohne etwas anzulegen: über das Lookup-Token oder die Formulardaten.
	 * @return array{child_id: ?int, guardian_id: ?int, first_name: string, last_name: string, birthdate: ?string}
	 */
	public function peekChild(array $reg, int $now): array {
		$token = isset($reg['lookup_token']) ? trim((string)$reg['lookup_token']) : '';
		if ($token !== '') {
			$ids = $this->verifyLookupToken($token, $now);
			if ($ids === null) {
				throw new ApiException('invalid lookup token', 422);
			}
			try {
				$child = $this->childMapper->find($ids['child_id']);
			} catch (\Throwable) {
				throw new ApiException('lookup token references unknown family', 422);
			}
			return ['child_id' => $child->getId(), 'guardian_id' => $child->getGuardianId(),
				'first_name' => $child->getFirstName(), 'last_name' => $child->getLastName(), 'birthdate' => $child->getBirthdate()];
		}
		$d = is_array($reg['child'] ?? null) ? $reg['child'] : [];
		$str = static fn (string $k): string => is_scalar($d[$k] ?? null) ? trim((string)$d[$k]) : '';
		return ['child_id' => null, 'guardian_id' => null, 'first_name' => $str('first_name'), 'last_name' => $str('last_name'), 'birthdate' => $str('birthdate') ?: null];
	}

	/** Merge-Verify: provisorischen Guardian in den bestehenden überführen. */
	public function mergeGuardians(int $childId, int $provisionalGid, int $existingGid): array {
		try {
			$child = $this->childMapper->find($childId);
			$from = $this->guardianMapper->find($provisionalGid);
			$into = $this->guardianMapper->find($existingGid);
		} catch (\Throwable) {
			throw new ApiException('unknown family', 404);
		}
		if ($child->getGuardianId() !== $from->getId()) {
			throw new ApiException('merge token mismatch', 422);
		}
		$merged = $this->mergeInto($from, $into, [$child]);
		$into->setConsent($into->getConsent() || $from->getConsent());
		$this->guardianMapper->update($into);
		$action = 'merged:' . $from->getId();
		if ($merged['dropped'] > 0) {
			$action .= ';emergency_contacts_dropped:' . $merged['dropped'];
		}
		$this->audit->diff('guardian', $into->getId(), null, ['_action' => $action]);
		return ['verified' => true, 'guardian_id' => $into->getId(), 'child_id' => $merged['replaced'][$child->getId()] ?? $child->getId()];
	}

	/**
	 * Kinder, Anmeldungen und Notfallkontakte von $from nach $into übernehmen und $from löschen. Steht ein Kind in
	 * beiden Familien, bleibt der Eintrag aus $into und bekommt Anmeldungen, Mitgliedschaft und Vorverkauf des anderen.
	 * $into speichert der Aufrufer; über die Einwilligung entscheidet er auch.
	 * @param Child[] $loaded bereits geladene Kinder von $from, damit sie nicht doppelt im Speicher liegen
	 * @return array{children: int[], replaced: array<int, int>, registrations: int[], dropped: int} replaced: gelöschtes Kind → bleibendes Kind
	 */
	public function mergeInto(Guardian $from, Guardian $into, array $loaded = []): array {
		$children = [];
		// Alle Kinder umhängen: eine gemeinsame Buchung kann mehrere enthalten.
		foreach ([...$this->childMapper->findForGuardian($from->getId()), ...$loaded] as $c) {
			$children[$c->getId()] = $c;
		}
		$known = [];
		foreach ($this->childMapper->findForGuardian($into->getId()) as $c) {
			$known[self::childKey($c)] = $c;
		}
		$replaced = [];
		foreach ($children as $id => $c) {
			$same = $known[self::childKey($c)] ?? null;
			if ($same !== null && $same->getId() !== $id) {
				$this->replaceChild($c, $same);
				$replaced[$id] = $same->getId();
				continue;
			}
			$known[self::childKey($c)] = $c;
			$c->setGuardianId($into->getId());
			$c->setLinkState(Child::LINK_CONFIRMED);
			$c->setUpdatedAt(time());
			$this->childMapper->update($c);
		}
		$regs = [];
		foreach ($this->regMapper->findForGuardian($from->getId()) as $reg) {
			$reg->setGuardianId($into->getId());
			$this->regMapper->update($reg);
			$regs[] = $reg->getId();
		}
		$dropped = $this->absorbContact($into, $from);
		$into->setLastUsedAt(max($into->getLastUsedAt(), $from->getLastUsedAt()));
		$into->setUpdatedAt(time());
		$this->guardianMapper->delete($from);
		return ['children' => array_values(array_diff(array_keys($children), array_keys($replaced))), 'replaced' => $replaced, 'registrations' => $regs, 'dropped' => $dropped];
	}

	private static function childKey(Child $c): string {
		return $c->getNameNorm() . '|' . $c->getBirthdate();
	}

	/** Doppelt gespeichertes Kind auflösen. Bestätigte Mitgliedschaft und gültiger Vorverkauf gehen nicht verloren. */
	public function replaceChild(Child $double, Child $keep): void {
		foreach ($this->regMapper->findForChild($double->getId()) as $reg) {
			$reg->setChildId($keep->getId());
			$this->regMapper->update($reg);
		}
		// Bei gleichem Stand zählt der Eintrag mit Mitgliedsnummer.
		$rank = static fn (?MembershipVerification $m): int => match ($m?->getStatus()) {
			null => 0, MembershipVerification::STATUS_VERIFIED => 6, MembershipVerification::STATUS_PENDING => 4, default => 2,
		} + ((string)$m?->getMemberNumber() !== '' ? 1 : 0);
		$m = $this->membershipMapper->findForChild($double->getId());
		if ($rank($m) > $rank($this->membershipMapper->findForChild($keep->getId()))) {
			$this->membershipMapper->share($m, $keep->getId());
		}
		foreach ($this->presaleAccessMapper->findForChild($double->getId()) as $access) {
			$own = $this->presaleAccessMapper->findPair($access->getEventId(), $keep->getId());
			if ($own !== null && ($own->getStatus() === PresaleAccess::STATUS_ACTIVE || $access->getStatus() !== PresaleAccess::STATUS_ACTIVE)) {
				continue;
			}
			if ($own !== null) {
				$this->presaleAccessMapper->delete($own);
			}
			$access->setChildId($keep->getId());
			$this->presaleAccessMapper->update($access);
		}
		$this->membershipMapper->deleteForChild($double->getId());
		$this->presaleAccessMapper->deleteForChild($double->getId());
		$keep->setLinkState(Child::LINK_CONFIRMED);
		$keep->setPurgeAfter(self::laterPurge($keep->getPurgeAfter(), $double->getPurgeAfter()));
		$keep->setUpdatedAt(time());
		$this->childMapper->update($keep);
		$this->childMapper->handOverVisits($double, $keep);
		$this->childMapper->delete($double);
		$this->audit->diff('child', $keep->getId(), null, ['_action' => 'merged:' . $double->getId()]);
	}

	/** null heißt: keine Frist. */
	private static function laterPurge(?int $a, ?int $b): ?int {
		return $a === null || $b === null ? null : max($a, $b);
	}

	/**
	 * Angaben ergänzen, ohne vorhandene zu überschreiben. Eine andere Person oder Nummer bleibt als Notfallkontakt erhalten.
	 * @return int wegen der Obergrenze entfallene Notfallkontakte
	 */
	private function absorbContact(Guardian $into, Guardian $from): int {
		$merged = self::absorbedContacts($into, $from);
		$fields = ['FamilyName', ...(self::samePerson($into, $from) ? ['Mobile', 'Phone'] : [])];
		if ((string)$into->getStreet() === '' && (string)$into->getZip() === '') {
			array_push($fields, 'Street', 'HouseNumber', 'Zip', 'City'); // nie zwei Adressen mischen
		}
		foreach ($fields as $f) {
			if ((string)$into->{'get' . $f}() === '' && (string)$from->{'get' . $f}() !== '') {
				$into->{'set' . $f}($from->{'get' . $f}());
			}
		}
		$into->applyEmergencyContacts($merged['contacts']);
		return $merged['dropped'];
	}

	private static function samePerson(Guardian $a, Guardian $b): bool {
		return self::normalizeName($a->getName(), '') === self::normalizeName($b->getName(), '');
	}

	/** @return array{contacts: list<array{name: string, phone: string}>, dropped: int} Notfallkontakte nach dem Zusammenführen */
	public static function absorbedContacts(Guardian $into, Guardian $from): array {
		$same = self::samePerson($into, $from);
		$key = static fn (?string $phone): string => self::emergencyContactKey(['name' => '', 'phone' => (string)$phone]);
		$own = [$key($into->getMobile()), $key($into->getPhone())];
		$extra = [];
		foreach (['Mobile', 'Phone'] as $f) {
			$phone = (string)$from->{'get' . $f}();
			$fills = $same && (string)$into->{'get' . $f}() === '';
			if ($phone !== '' && !$fills && !in_array($key($phone), $own, true)) {
				$extra[] = ['name' => $from->getName(), 'phone' => $phone];
			}
		}
		return self::mergeEmergencyContacts($into->emergencyContacts(), [...$from->emergencyContacts(), ...$extra]);
	}

	/**
	 * Vergleichsschlüssel einer Familie: E-Mail, Nachname und Adresse. null, wenn etwas davon fehlt.
	 * „Musterstr. 5 a“ und „Musterstraße 5a“ gelten als gleich, den Ort legt die Postleitzahl fest.
	 */
	public static function familyKey(Guardian $g): ?string {
		$email = mb_strtolower(trim((string)$g->getEmail()), 'UTF-8');
		$name = trim($g->getName());
		$last = str_contains($name, ',') ? strstr($name, ',', true) : (string)preg_replace('/^.*\s/us', '', $name);
		$last = self::normalizeName($last, '');
		$street = str_replace('strasse', 'str', self::normalizeName((string)$g->getStreet(), (string)$g->getHouseNumber()));
		$zip = (string)preg_replace('/\D/', '', (string)$g->getZip());
		return $email === '' || $last === '' || $street === '' || $zip === '' ? null : implode('|', [$email, $last, $street, $zip]);
	}

	/**
	 * Dürfen zwei Familien ohne Rückfrage eine werden? Nur, wenn sich an der Einwilligung nichts ändert und nichts länger
	 * gespeichert bleibt: beide mit Einwilligung, oder beide ohne und mit derselben Löschfrist.
	 */
	public static function sameRetention(bool $consentA, ?int $purgeA, bool $consentB, ?int $purgeB): bool {
		if ($consentA !== $consentB) {
			return false;
		}
		return $consentA || $purgeA === $purgeB || ($purgeA !== null && $purgeB !== null && abs($purgeA - $purgeB) < 86400);
	}

	/** Wann die letzten Daten einer Familie gelöscht werden. */
	public function familyPurge(Guardian $g): ?int {
		$children = $this->childMapper->findForGuardian($g->getId());
		return $children === [] ? $g->getPurgeAfter()
			: array_reduce($children, static fn (?int $max, Child $c) => self::laterPurge($max, $c->getPurgeAfter()), 0);
	}

	/**
	 * Bestehende Familie zu einer Anmeldung ohne Code. Gibt es mehrere, zählt zuerst das Kind, dann die letzte Nutzung.
	 * @return ?array{0: Guardian, 1: ?Child}
	 */
	private function matchFamily(Guardian $form, array $childData, bool $consent, ?string $eventEnd, int $now): ?array {
		$key = self::familyKey($form);
		if ($key === null) {
			return null;
		}
		$best = null;
		foreach ($this->guardianMapper->findAllByEmail((string)$form->getEmail()) as $g) {
			if (self::familyKey($g) !== $key
				|| !self::sameRetention($g->getConsent(), $this->familyPurge($g), $consent, $this->computeChildPurge($consent, $eventEnd, $now))) {
				continue;
			}
			$child = $this->findChildOf($g, $childData);
			if ($best === null || [$child !== null, $g->getLastUsedAt()] > [$best[1] !== null, $best[0]->getLastUsedAt()]) {
				$best = [$g, $child];
			}
		}
		return $best;
	}

	/**
	 * Alle gespeicherten Datensätze derselben Familie (E-Mail, Nachname, Adresse) und das angemeldete Kind darin.
	 * Anders als beim Zusammenführen spielt die Einwilligung keine Rolle: Es geht nur um den Geschwisterpreis.
	 * @param ?int $guardianId bekannte Familie, sonst zählen die Formulardaten
	 * @param array{child_id?: ?int, first_name?: string, last_name?: string, birthdate?: ?string} $child
	 * @return array{guardians: int[], children: int[]}
	 */
	public function sameFamily(?int $guardianId, mixed $guardianData, array $child, int $now): array {
		$guardians = $guardianId === null ? [] : [$guardianId];
		$children = isset($child['child_id']) ? [$child['child_id']] : [];
		if ($guardianId !== null) {
			$form = $this->guardianMapper->findByIds([$guardianId])[0] ?? new Guardian();
		} else {
			$form = new Guardian();
			if (is_array($guardianData)) {
				$this->applyGuardianData($form, $guardianData, $now);
			}
		}
		$key = self::familyKey($form);
		foreach ($key === null ? [] : $this->guardianMapper->findAllByEmail((string)$form->getEmail()) as $g) {
			if (self::familyKey($g) !== $key) {
				continue;
			}
			$guardians[] = $g->getId();
			$known = $this->findChildOf($g, $child);
			if ($known !== null) {
				$children[] = $known->getId();
			}
		}
		return ['guardians' => array_values(array_unique($guardians)), 'children' => array_values(array_unique($children))];
	}

	public static function isValidDate(string $date): bool {
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			return false;
		}
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		return $dt !== false && $dt->format('Y-m-d') === $date;
	}

	private static function boundedString(mixed $value, string $field, int $maxLength): string {
		if (!is_string($value) && !is_numeric($value)) {
			throw new ApiException('invalid ' . $field, 422);
		}
		$value = trim((string)$value);
		if (mb_strlen($value) > $maxLength) {
			throw new ApiException($field . ' too long', 422);
		}
		return $value;
	}

	private function applyGuardianData(Guardian $g, array $d, int $now): void {
		$before = $g->jsonSerialize();
		foreach (self::GUARDIAN_FIELD_LENGTHS as $k => $maxLength) {
			if (array_key_exists($k, $d) && $d[$k] !== null) {
				$v = self::boundedString($d[$k], 'guardian.' . $k, $maxLength);
				// Leere Felder ueberspringen: ein Formular-Feld, das der/die
				// Sorgeberechtigte leer laesst, darf Bestandsdaten nicht loeschen.
				if ($v === '') {
					continue;
				}
				$setter = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)));
				$g->$setter($v);
			}
		}
		if (is_array($d['emergency_contacts'] ?? null)) {
			// Die Angaben aus dem Formular stehen vorn; bisherige Kontakte bleiben dahinter
			// erhalten, außer die Familie hat sie im Formular ausdrücklich entfernt.
			$stored = [];
			foreach ($g->getId() === null ? [] : $before['emergency_contacts'] as $c) {
				$stored[$this->emergencyContactRef($g->getId(), $c)] = $c;
			}
			$sent = [];
			foreach ($d['emergency_contacts'] as $c) {
				if (!is_array($c) || !isset($c['ref'])) {
					$sent[] = $c;
				} elseif (is_string($c['ref']) && isset($stored[$c['ref']])) {
					$sent[] = $stored[$c['ref']];
				}
			}
			$new = self::normalizeEmergencyContacts($sent);
			$removed = is_array($d['emergency_contacts_removed'] ?? null) ? array_filter($d['emergency_contacts_removed'], 'is_string') : [];
			$kept = $stored === [] ? $before['emergency_contacts'] : array_values(array_diff_key($stored, array_flip($removed)));
			// Ohne einen einzigen neuen oder behaltenen Kontakt bleibt der Bestand unverändert.
			if ($new !== []) {
				$g->applyEmergencyContacts(self::mergeEmergencyContacts($new, $kept)['contacts']);
			}
		}
		if ($g->getId() !== null) {
			$this->audit->diff('guardian', $g->getId(), $before, $g->jsonSerialize());
		}
	}

	/** Neue Familie aus der Familienansicht. */
	public function newFamily(array $guardian, string $lastName, bool $consent, int $now): Guardian {
		$g = $this->createGuardian($guardian, ['last_name' => $lastName], ['consent' => $consent], $now);
		$this->audit->diff('guardian', $g->getId(), null, ['_action' => 'created']);
		return $g;
	}

	/** Angaben zu einer neuen Familie. Das Team weiß vielleicht nicht alles; was da ist, muss stimmen. */
	public static function checkContact(array $guardian): void {
		if (self::boundedString($guardian['name'] ?? '', 'guardian.name', 255) === '') {
			throw new ApiException('Please enter the name of the parent or guardian', 422);
		}
		$email = self::boundedString($guardian['email'] ?? '', 'guardian.email', 320);
		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
			throw new ApiException('Please enter a valid email address', 422);
		}
	}

	/** Weiteres Kind einer Familie; ist es dort schon gespeichert, bleibt es bei diesem Eintrag. */
	public function addChild(Guardian $guardian, array $child, ?string $eventEnd, int $now): Child {
		$known = $this->findChildOf($guardian, $child);
		if ($known !== null) {
			return $known;
		}
		$c = $this->createChild($child, $guardian, $eventEnd, $now);
		$this->audit->diff('child', $c->getId(), null, ['_action' => 'created']);
		return $c;
	}

	/** Anmeldung durch das Team: Ohne Einwilligung bleiben die Daten so lange, wie diese Veranstaltung sie braucht. */
	public function keepForEvent(Guardian $guardian, Child $child, ?string $eventEnd, int $now): void {
		$this->touchUsage($guardian, $child, $now);
		if (!$guardian->getConsent()) {
			$child->setPurgeAfter(self::laterPurge($child->getPurgeAfter(), $this->computeChildPurge(false, $eventEnd, $now)));
		}
		$guardian->setUpdatedAt($now);
		$child->setUpdatedAt($now);
		$this->guardianMapper->update($guardian);
		$this->childMapper->update($child);
	}

	private function createGuardian(array $d, array $childData, array $reg, int $now): Guardian {
		$g = new Guardian();
		$this->applyGuardianData($g, $d, $now);
		if ($g->getName() === '') {
			throw new ApiException('guardian.name required', 422);
		}
		$g->setFamilyName(self::defaultFamilyName(self::boundedString($childData['last_name'] ?? '', 'child.last_name', 255)));
		$g->setConsent(!empty($reg['consent']));
		$g->setLastUsedAt($now);
		$g->setCreatedAt($now);
		$g->setUpdatedAt($now);
		$g->setPurgeAfter($this->computeGuardianPurge($g, $now));
		return $this->guardianMapper->insert($g);
	}

	private function createChild(array $d, Guardian $g, ?string $eventEnd, int $now, bool $consent = true): Child {
		$c = new Child();
		$this->applyChildData($c, $d);
		$c->setGuardianId($g->getId());
		$c->setLinkState(Child::LINK_CONFIRMED);
		$c->setPurgeAfter($this->computeChildPurge($consent && $g->getConsent(), $eventEnd, $now));
		$c->setCreatedAt($now);
		$c->setUpdatedAt($now);
		return $this->childMapper->insert($c);
	}

	public function applyChildData(Child $c, array $d): void {
		$first = self::boundedString($d['first_name'] ?? '', 'child.first_name', 255);
		$last = self::boundedString($d['last_name'] ?? '', 'child.last_name', 255);
		$birthdate = self::boundedString($d['birthdate'] ?? '', 'child.birthdate', 10);
		$nameNorm = self::normalizeName($first, $last);
		if ($first === '' || $last === '' || !self::isValidDate($birthdate) || mb_strlen($nameNorm) > 255) {
			throw new ApiException('child first_name, last_name and birthdate (Y-m-d) required', 422);
		}
		$c->setFirstName($first);
		$c->setLastName($last);
		$c->setBirthdate($birthdate);
		$c->setNameNorm($nameNorm);
	}

	/** Einwilligung → rollierende Frist ab letzter Nutzung; sonst Event-Ende + Karenz. */
	public function computeChildPurge(bool $consent, ?string $eventEnd, int $now): ?int {
		if ($consent) {
			return $now + $this->retentionMonths() * 30 * 86400;
		}
		$end = $eventEnd !== null ? (int)(strtotime($eventEnd) ?: $now) : $now;
		return $end + $this->graceDays() * 86400;
	}

	private function computeGuardianPurge(Guardian $g, int $now): int {
		return $g->getConsent()
			? $now + $this->retentionMonths() * 30 * 86400
			: $now + $this->graceDays() * 86400;
	}

	private function touchUsage(Guardian $g, Child $c, int $now): void {
		$g->setLastUsedAt($now);
		if ($g->getConsent()) {
			$purge = $now + $this->retentionMonths() * 30 * 86400;
			$g->setPurgeAfter($purge);
			$c->setPurgeAfter($purge);
		}
	}

	private function retentionMonths(): int {
		$v = (int)$this->moduleConfig->get('family_retention_months', '24');
		return max(1, $v);
	}

	private function graceDays(): int {
		$v = (int)$this->moduleConfig->get('family_grace_days', '90');
		return max(0, $v);
	}

	/**
	 * Fällige Datensätze löschen: Kind-PII + verknüpfte Registrierungen
	 * anonymisieren, verwaiste Guardians entfernen. Zahlungsdaten bleiben.
	 * @return array{children: int, guardians: int}
	 */
	public function purgeDue(int $now): array {
		$purgedChildren = 0;
		foreach ($this->childMapper->findDueForPurge($now) as $child) {
			$this->eraseChild($child, 'purged');
			$purgedChildren++;
		}
		$purgedGuardians = 0;
		foreach ($this->guardianMapper->findDueForPurge($now) as $guardian) {
			if ($this->childMapper->findForGuardian($guardian->getId()) !== []) {
				continue;
			}
			$this->eraseGuardian($guardian, 'purged');
			$purgedGuardians++;
		}
		return ['children' => $purgedChildren, 'guardians' => $purgedGuardians];
	}

	/**
	 * Nach dem Archivieren: Familien ohne Einwilligung löschen, die keine andere Veranstaltung mehr braucht.
	 * Die Anmeldungen der archivierten Veranstaltung sind da schon anonymisiert.
	 * @param int[] $childIds
	 * @param int[] $guardianIds
	 */
	public function eraseUnneeded(array $childIds, array $guardianIds): void {
		$guardians = [];
		foreach ($this->childMapper->findByIds($childIds) as $child) {
			$guardians[$child->getGuardianId()] ??= $this->guardianMapper->findByIds([$child->getGuardianId()])[0] ?? null;
			$consent = $guardians[$child->getGuardianId()]?->getConsent() ?? false;
			if (!$consent && $this->regMapper->findForChild($child->getId()) === []) {
				$this->eraseChild($child, 'purged');
			}
		}
		foreach ($this->guardianMapper->findByIds(array_values(array_unique([...$guardianIds, ...array_keys($guardians)]))) as $guardian) {
			if (!$guardian->getConsent() && $this->childMapper->findForGuardian($guardian->getId()) === []
				&& $this->regMapper->findForGuardian($guardian->getId()) === []) {
				$this->eraseGuardian($guardian, 'purged');
			}
		}
	}

	/** Kind mit allem löschen, was an ihm hängt. Anmeldungen bleiben ohne Personendaten, auch das Protokoll vergisst die Werte. */
	public function eraseChild(Child $child, string $action): void {
		foreach ($this->regMapper->findForChild($child->getId()) as $reg) {
			$this->anonymizeRegistration($reg);
		}
		$this->presaleAccessMapper->deleteForChild($child->getId());
		$this->membershipMapper->deleteForChild($child->getId());
		$this->childMapper->delete($child);
		$this->changeLog->forgetValues('child', [$child->getId()]);
		$this->audit->diff('child', $child->getId(), null, ['_action' => $action]);
	}

	public function eraseGuardian(Guardian $guardian, string $action): void {
		foreach ($this->regMapper->findForGuardian($guardian->getId()) as $reg) {
			$this->anonymizeRegistration($reg);
		}
		$this->guardianMapper->delete($guardian);
		$this->changeLog->forgetValues('guardian', [$guardian->getId()]);
		$this->audit->diff('guardian', $guardian->getId(), null, ['_action' => $action]);
	}

	public function anonymizeRegistration($reg): void {
		$reg->setName(self::ANONYMIZED_NAME);
		$reg->setEmail(null);
		$reg->setPhone(null);
		$reg->setData('{}');
		$reg->setPhotoConsent(null);
		$reg->setConsents(null);
		$reg->setCancelReason(null);
		$reg->setMemberRejectReason(null);
		$reg->setChildId(null);
		$reg->setGuardianId(null);
		$reg->setUpdatedAt(time());
		$this->regMapper->update($reg);
		$this->changeLog->forgetValues('registration', [$reg->getId()]);
	}
}
