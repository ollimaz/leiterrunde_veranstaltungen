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
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;

/**
 * Familien-Datenbank: Sorgeberechtigte + Kinder, datensparsamer Lookup
 * (Name+Geburtsdatum → maskierte Kontaktdaten + signiertes Token) und
 * Aufbewahrung/Löschung (Einwilligung oder feste Frist).
 */
class FamilyService {
	public const LOOKUP_TOKEN_TTL = 7200;
	public const MERGE_TOKEN_TTL = 14 * 86400;
	public const PENDING_LINK_DAYS = 30;
	public const ANONYMIZED_NAME = '(gelöscht)';

	public function __construct(
		private GuardianMapper $guardianMapper,
		private ChildMapper $childMapper,
		private RegistrationMapper $regMapper,
		private ModuleConfigService $moduleConfig,
		private SettingsService $settings,
		private AuditService $audit,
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

	private function mac(string $context, string $body): string {
		return hash_hmac('sha256', $context . '|' . $body, $this->settings->get('shared_secret'));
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
	 * @return array{found: string|bool, masked_email?: ?string, masked_phone?: ?string, lookup_token?: string, expires_at?: int}
	 */
	public function lookup(string $firstName, string $lastName, string $birthdate): array {
		$firstName = trim($firstName);
		$lastName = trim($lastName);
		$birthdate = trim($birthdate);
		if ($firstName === '' || $lastName === ''
			|| \DateTimeImmutable::createFromFormat('!Y-m-d', $birthdate) === false) {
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
		$this->audit->diff('child', $child->getId(), null, ['_action' => 'lookup_hit']);
		return [
			'found' => true,
			'masked_email' => self::maskEmail($guardian->getEmail()),
			'masked_phone' => self::maskPhone($guardian->getMobile() ?? $guardian->getPhone()),
			'lookup_token' => $this->issueLookupToken($child->getId(), $guardian->getId()),
			'expires_at' => time() + self::LOOKUP_TOKEN_TTL,
		];
	}

	/**
	 * Familienzuordnung bei eingehender Registrierung.
	 * Token-Treffer → bestehende Datensätze + Guardian-Aktualisierung.
	 * Sonst → neuer Guardian + Kind; E-Mail-Kollision liefert merge_token.
	 * @return array{child: ?Child, guardian: ?Guardian, email_match: bool, merge_token: ?string}
	 */
	public function resolveFamily(array $reg, ?string $eventEnd, int $now): array {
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
			$this->applyGuardianData($guardian, $reg['guardian'] ?? [], $now);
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

		$guardian = $this->createGuardian($guardianData, $reg, $now);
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
		$child->setGuardianId($into->getId());
		$child->setLinkState(Child::LINK_CONFIRMED);
		$child->setUpdatedAt(time());
		$this->childMapper->update($child);
		foreach ($this->regMapper->findForGuardian($from->getId()) as $reg) {
			$reg->setGuardianId($into->getId());
			$reg->setUpdatedAt(time());
			$this->regMapper->update($reg);
		}
		$into->setConsent($into->getConsent() || $from->getConsent());
		$into->setLastUsedAt(max($into->getLastUsedAt(), $from->getLastUsedAt()));
		$into->setUpdatedAt(time());
		$this->guardianMapper->update($into);
		$this->guardianMapper->delete($from);
		$this->audit->diff('guardian', $into->getId(), null, ['_action' => 'merged:' . $from->getId()]);
		return ['verified' => true, 'guardian_id' => $into->getId(), 'child_id' => $child->getId()];
	}

	private function applyGuardianData(Guardian $g, array $d, int $now): void {
		$before = $g->jsonSerialize();
		foreach (['name', 'email', 'phone', 'mobile', 'street', 'house_number', 'zip', 'city', 'emergency_name', 'emergency_phone'] as $k) {
			if (array_key_exists($k, $d) && $d[$k] !== null) {
				$v = mb_substr(trim((string)$d[$k]), 0, 320);
				// Leere Felder ueberspringen: ein Formular-Feld, das der/die
				// Sorgeberechtigte leer laesst, darf Bestandsdaten nicht loeschen.
				if ($v === '') {
					continue;
				}
				$setter = 'set' . str_replace(' ', '', ucwords(str_replace('_', ' ', $k)));
				$g->$setter($v);
			}
		}
		if ($g->getId() !== null) {
			$this->audit->diff('guardian', $g->getId(), $before, $g->jsonSerialize());
		}
	}

	private function createGuardian(array $d, array $reg, int $now): Guardian {
		$g = new Guardian();
		$this->applyGuardianData($g, $d, $now);
		if ($g->getName() === '') {
			throw new ApiException('guardian.name required', 422);
		}
		$g->setConsent(!empty($reg['consent']));
		$g->setLastUsedAt($now);
		$g->setCreatedAt($now);
		$g->setUpdatedAt($now);
		$g->setPurgeAfter($this->computeGuardianPurge($g, $now));
		return $this->guardianMapper->insert($g);
	}

	private function createChild(array $d, Guardian $g, ?string $eventEnd, int $now): Child {
		$first = mb_substr(trim((string)($d['first_name'] ?? '')), 0, 255);
		$last = mb_substr(trim((string)($d['last_name'] ?? '')), 0, 255);
		$birthdate = trim((string)($d['birthdate'] ?? ''));
		if ($first === '' || $last === '' || \DateTimeImmutable::createFromFormat('!Y-m-d', $birthdate) === false) {
			throw new ApiException('child first_name, last_name and birthdate (Y-m-d) required', 422);
		}
		$c = new Child();
		$c->setGuardianId($g->getId());
		$c->setFirstName($first);
		$c->setLastName($last);
		$c->setBirthdate($birthdate);
		$c->setNameNorm(self::normalizeName($first, $last));
		$c->setLinkState(Child::LINK_CONFIRMED);
		$c->setPurgeAfter($this->computeChildPurge($g->getConsent(), $eventEnd, $now));
		$c->setCreatedAt($now);
		$c->setUpdatedAt($now);
		return $this->childMapper->insert($c);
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
			foreach ($this->regMapper->findForChild($child->getId()) as $reg) {
				$this->anonymizeRegistration($reg);
			}
			$this->childMapper->delete($child);
			$this->audit->diff('child', $child->getId(), null, ['_action' => 'purged']);
			$purgedChildren++;
		}
		$purgedGuardians = 0;
		foreach ($this->guardianMapper->findDueForPurge($now) as $guardian) {
			if ($this->childMapper->findForGuardian($guardian->getId()) !== []) {
				continue;
			}
			foreach ($this->regMapper->findForGuardian($guardian->getId()) as $reg) {
				$this->anonymizeRegistration($reg);
			}
			$this->guardianMapper->delete($guardian);
			$this->audit->diff('guardian', $guardian->getId(), null, ['_action' => 'purged']);
			$purgedGuardians++;
		}
		return ['children' => $purgedChildren, 'guardians' => $purgedGuardians];
	}

	private function anonymizeRegistration($reg): void {
		$reg->setName(self::ANONYMIZED_NAME);
		$reg->setEmail(null);
		$reg->setPhone(null);
		$reg->setData('{}');
		$reg->setChildId(null);
		$reg->setGuardianId(null);
		$reg->setUpdatedAt(time());
		$this->regMapper->update($reg);
	}
}
