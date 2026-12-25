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
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Families that were stored more than once: merge the certain ones, point out
 * the possible ones and let the team merge those by hand.
 */
class FamilyMergeService {
	public function __construct(
		private GuardianMapper $guardians,
		private ChildMapper $children,
		private RegistrationMapper $registrations,
		private EventMapper $events,
		private FamilyService $families,
		private AuditService $audit,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Merge families with the same email, surname and address. The oldest one
	 * stays. Families with different consent or retention are left alone.
	 * @return array{merged: int, skipped: int}
	 */
	public function mergeCertain(): array {
		$groups = [];
		foreach ($this->guardians->findWithEmail() as $g) {
			$key = FamilyService::familyKey($g);
			if ($key !== null) {
				$groups[$key][] = $g;
			}
		}
		$out = ['merged' => 0, 'skipped' => 0];
		foreach (array_filter($groups, static fn (array $g) => count($g) > 1) as $group) {
			$kept = [];
			foreach ($group as $from) {
				$into = null;
				foreach ($kept as $k) {
					if (FamilyService::sameRetention($k->getConsent(), $this->families->familyPurge($k), $from->getConsent(), $this->families->familyPurge($from))
						&& FamilyService::absorbedContacts($k, $from)['dropped'] === 0) {
						$into = $k;
						break;
					}
				}
				if ($into === null) {
					$out['skipped'] += $kept === [] ? 0 : 1;
					$kept[] = $from;
					continue;
				}
				try {
					$this->store($from, $into, $into->getConsent());
					$out['merged']++;
				} catch (\Throwable $e) {
					// The other families must not wait for this one. Its rows are unchanged.
					$this->logger->error('Leiterrunde Veranstaltungen: families ' . $from->getId() . ' and ' . $into->getId() . ' could not be merged', ['exception' => $e]);
					$out['skipped']++;
					break;
				}
			}
		}
		return $out;
	}

	/** By hand. Without the consent of both, the data stays only as long as the events need it. */
	public function merge(int $fromId, int $intoId, ?int $now = null): Guardian {
		if ($fromId === $intoId) {
			throw new ApiException('Please select another family', 422);
		}
		$from = $this->guardians->find($fromId);
		$into = $this->guardians->find($intoId);
		if (FamilyService::absorbedContacts($into, $from)['dropped'] > 0) {
			throw new ApiException('Together the families have too many emergency contacts. Remove some first.', 422);
		}
		$shorten = $from->getConsent() !== $into->getConsent();
		$this->store($from, $into, $from->getConsent() && $into->getConsent(), $shorten ? $now ?? time() : null);
		return $into;
	}

	/**
	 * The same child stored twice in one family, because its name or birthdate was misspelled once. $intoId stays with
	 * its name. All registrations stay as they are; two for the same event show up as doubles for the team to decide.
	 */
	public function mergeChildren(int $fromId, int $intoId): Child {
		if ($fromId === $intoId) {
			throw new ApiException('Please select another child', 422);
		}
		$from = $this->children->find($fromId);
		$into = $this->children->find($intoId);
		if ($from->getGuardianId() !== $into->getGuardianId()) {
			throw new ApiException('These children belong to different families. Merge the families first.', 422);
		}
		$this->db->beginTransaction();
		try {
			$moved = $this->registrations->findForChild($fromId);
			$this->families->replaceChild($from, $into);
			foreach ($moved as $r) {
				// A name that somebody changed in the registration itself stays.
				if ($r->getName() === self::fullName($from)) {
					$r->setName(self::fullName($into));
				}
				$r->setChildId($intoId);
				$this->registrations->update($r);
			}
			// Ids only, so that a wrong merge can be taken apart again.
			$this->audit->diff('child', $intoId, null, ['merged_records' => ['child' => $fromId, 'registrations' => array_map(static fn ($r) => $r->getId(), $moved)]]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $into;
	}

	private static function fullName(Child $c): string {
		return trim($c->getFirstName() . ' ' . $c->getLastName());
	}

	private function store(Guardian $from, Guardian $into, bool $consent, ?int $shortenNow = null): void {
		$this->db->beginTransaction();
		try {
			$result = $this->families->mergeInto($from, $into);
			$into->setConsent($consent);
			if ($into->getPurgeAfter() !== null && $from->getPurgeAfter() !== null) {
				$into->setPurgeAfter(max($into->getPurgeAfter(), $from->getPurgeAfter()));
			}
			if ($shortenNow !== null) {
				$this->shorten($into, $shortenNow);
			}
			$this->guardians->update($into);
			$this->audit->diff('guardian', $into->getId(), null, ['_action' => 'merged:' . $from->getId()]);
			// Ids only, so that a wrong merge can be taken apart again.
			$this->audit->diff('guardian', $into->getId(), null, ['merged_records' => ['family' => $from->getId()] + array_diff_key($result, ['dropped' => 0])]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function shorten(Guardian $g, int $now): void {
		$latest = 0;
		foreach ($this->children->findForGuardian($g->getId()) as $c) {
			$end = date('Y-m-d', $now);
			foreach ($this->registrations->findForChild($c->getId()) as $r) {
				$event = $this->events->find($r->getEventId());
				$end = max($end, $event->getEndDate() ?? $event->getStartDate() ?? '');
			}
			$purge = $this->families->computeChildPurge(false, $end, $now);
			$c->setPurgeAfter(min($purge, $c->getPurgeAfter() ?? $purge));
			$this->children->update($c);
			$latest = max($latest, $c->getPurgeAfter());
		}
		$g->setPurgeAfter($latest ?: $this->families->computeChildPurge(false, null, $now));
	}

	/**
	 * Families that may be the same: same email address, or the same child.
	 * @param Guardian[] $guardians
	 * @param array<int, Child[]> $children by family
	 * @return array<int, list<int>> family → the others
	 */
	public static function possibleDoubles(array $guardians, array $children): array {
		$groups = [];
		foreach ($guardians as $g) {
			$email = mb_strtolower(trim((string)$g->getEmail()), 'UTF-8');
			if ($email !== '') {
				$groups['mail|' . $email][] = $g->getId();
			}
			foreach ($children[$g->getId()] ?? [] as $c) {
				$groups['child|' . $c->getNameNorm() . '|' . $c->getBirthdate()][] = $g->getId();
			}
		}
		$out = [];
		foreach ($groups as $ids) {
			foreach ($ids as $id) {
				foreach ($ids as $other) {
					if ($other !== $id) {
						$out[$id][$other] = $other;
					}
				}
			}
		}
		return array_map('array_values', $out);
	}
}
