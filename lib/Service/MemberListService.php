<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Member;
use OCA\LeiterrundeVeranstaltungen\Db\MemberMapper;

/**
 * The association's own member list. A registration that names a number from
 * this list together with the matching name counts as a confirmed member.
 */
class MemberListService {
	public const MAX_IMPORT_BYTES = 2_000_000;
	public const MAX_MEMBERS = 10000;
	private const HEADER_WORDS = ['nummer', 'nr', 'number', 'mitgliedsnummer', 'mitgliedsnr', 'mitglied', 'membernumber'];

	public function __construct(
		private MemberMapper $mapper,
		private EventMapper $eventMapper,
		private MembershipService $memberships,
		private AuditService $audit,
	) {
	}

	/** Compare numbers without spaces, separators, case and leading zeros. */
	public static function normalizeNumber(string $number): string {
		$s = (string)preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($number, 'UTF-8'));
		$trimmed = ltrim($s, '0');
		return $trimmed === '' ? $s : $trimmed;
	}

	public function hasMembers(): bool {
		return $this->mapper->countAll() > 0;
	}

	/** True if the number is on the list and belongs to this person. */
	public function check(string $number, string $firstName, string $lastName, ?string $birthdate = null): bool {
		$norm = self::normalizeNumber($number);
		if ($norm === '' || mb_strlen($norm) > 50) {
			return false;
		}
		foreach ($this->mapper->findByNumber($norm) as $m) {
			if (self::sameName($m, $firstName, $lastName)
				&& ($m->getBirthdate() === null || $birthdate === null || $birthdate === '' || $m->getBirthdate() === $birthdate)) {
				return true;
			}
		}
		return false;
	}

	/** Last names must match; for first names the first one is enough ("Max" = "Max Moritz"). */
	private static function sameName(Member $m, string $firstName, string $lastName): bool {
		$last = FamilyService::normalizeName('', $lastName);
		if ($last === '' || $last !== FamilyService::normalizeName('', $m->getLastName())) {
			return false;
		}
		$first = static fn (string $s): string => FamilyService::normalizeName((string)(preg_split('/[\s\-]+/u', trim($s))[0] ?? ''), '');
		$given = $first($firstName);
		return $given !== '' && $given === $first($m->getFirstName());
	}

	/**
	 * Read a pasted or uploaded list: number; first name; last name[; birthdate].
	 * @return Member[]
	 */
	public function parse(string $text, ?int $now = null): array {
		if (strlen($text) > self::MAX_IMPORT_BYTES || !mb_check_encoding($text, 'UTF-8')) {
			throw new ApiException('The list is too large or not readable', 422);
		}
		$now ??= time();
		$text = (string)preg_replace('/^\x{FEFF}/u', '', $text);
		$members = [];
		$seen = [];
		foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $line) {
			if (trim($line, " \t;,") === '') {
				continue;
			}
			$sep = str_contains($line, "\t") ? "\t" : (str_contains($line, ';') ? ';' : ',');
			$cells = array_map(static fn ($c) => trim((string)$c), str_getcsv($line, $sep, '"', ''));
			if ($members === [] && in_array(strtolower((string)preg_replace('/[^A-Za-z]/', '', $cells[0])), self::HEADER_WORDS, true)) {
				continue;
			}
			$number = $cells[0];
			$norm = self::normalizeNumber($number);
			$first = $cells[1] ?? '';
			$last = $cells[2] ?? '';
			$birthdate = self::parseDate($cells[3] ?? '');
			if ($norm === '' || $first === '' || $last === '' || $birthdate === false
				|| mb_strlen($number) > 50 || mb_strlen($first) > 255 || mb_strlen($last) > 255) {
				throw new ApiException('Line %s: number, first name and last name are required, the birthdate is optional', 422, [(string)($i + 1)]);
			}
			$key = $norm . '|' . FamilyService::normalizeName($first, $last);
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$m = new Member();
			$m->setMemberNumber($number);
			$m->setNumberNorm($norm);
			$m->setFirstName($first);
			$m->setLastName($last);
			$m->setBirthdate($birthdate);
			$m->setCreatedAt($now);
			$members[] = $m;
			if (count($members) > self::MAX_MEMBERS) {
				throw new ApiException('The list is too large or not readable', 422);
			}
		}
		if ($members === []) {
			throw new ApiException('The list contains no members', 422);
		}
		return $members;
	}

	private static function parseDate(string $v): string|null|false {
		if ($v === '') {
			return null;
		}
		foreach (['Y-m-d', 'd.m.Y', 'j.n.Y'] as $format) {
			$d = \DateTimeImmutable::createFromFormat('!' . $format, $v);
			if ($d !== false && $d->format($format) === $v) {
				return $d->format('Y-m-d');
			}
		}
		return false;
	}

	/** @return array{imported: int, total: int, revoked: int} */
	public function import(string $text, bool $replace): array {
		$members = $this->parse($text);
		$had = $this->hasMembers();
		if (!$replace) {
			$known = [];
			foreach ($this->mapper->findAll() as $m) {
				$known[$m->getNumberNorm() . '|' . FamilyService::normalizeName($m->getFirstName(), $m->getLastName())] = true;
			}
			$members = array_values(array_filter($members, static fn (Member $m) => !isset($known[$m->getNumberNorm() . '|' . FamilyService::normalizeName($m->getFirstName(), $m->getLastName())])));
		}
		$this->mapper->import($members, $replace);
		// 1, not 0: Nextcloud does not store a 0 that equals the default, and the column must not be empty.
		$this->audit->diff('member_list', 1, null, ['_action' => ($replace ? 'replaced:' : 'added:') . count($members)]);
		$revoked = $replace ? $this->revokeMissing() : 0;
		$this->announce($had);
		return ['imported' => count($members), 'total' => $this->mapper->countAll(), 'revoked' => $revoked];
	}

	public function delete(int $id): void {
		$m = $this->mapper->find($id);
		$this->mapper->delete($m);
		$this->audit->diff('member_list', $id, null, ['_action' => 'deleted']);
		$this->revokeMissing();
		$this->announce(true);
	}

	/** Memberships that only exist because of the list end with the list entry. */
	private function revokeMissing(): int {
		return $this->memberships->revokeListed(fn (string $number): bool => $this->mapper->findByNumber(self::normalizeNumber($number)) !== []);
	}

	/** The website shows the number field only if there is something to check it against. */
	private function announce(bool $had): void {
		if ($had !== $this->hasMembers()) {
			$this->eventMapper->markPublishedForSync();
		}
	}
}
