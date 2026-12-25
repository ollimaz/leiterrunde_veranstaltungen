<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCP\IDBConnection;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Notices and gently slows unusual reads of stored family data, and can shut a
 * single signed-in account out until the team re-opens it.
 *
 * It counts how many *different* families one source opens inside a short
 * window. A registration wave does not count: ordinary registrations are never
 * recorded here, and each family opening its own page only ever reaches its own
 * one family. What stands out is a single source reaching many different
 * families at once. The shared website channel is only watched, never slowed or
 * shut, so a busy registration start cannot affect parents at all; a single
 * signed-in account can be slowed and then shut, because that only ever affects
 * that one account.
 */
class ActivityGuardService {
	public const CHANNEL_WEB = 'web';
	public const CHANNEL_USER = 'user';
	public const WEB_ACTOR = 'website';

	public const STAGE_WATCH = 1;
	public const STAGE_SLOW = 2;
	public const STAGE_LOCK = 3;

	private const PRUNE_AFTER = 7 * 86400;

	public function __construct(
		private IDBConnection $db,
		private ModuleConfigService $config,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	private function on(): bool {
		return $this->config->get('activity_guard', '1') !== '0';
	}

	private function num(string $key, int $default): int {
		$v = $this->config->get($key, (string)$default);
		return is_numeric($v) ? max(0, (int)$v) : $default;
	}

	private function windowSeconds(): int {
		return max(60, $this->num('activity_window_min', 10) * 60);
	}

	/**
	 * Stage a count maps to, already capped per channel. Pure, so the thresholds
	 * can be checked on their own: the website channel is slowed at most, never
	 * shut, so that a busy registration start can never lock out every family.
	 */
	public static function cappedStage(string $channel, int $n, int $watch, int $slow, int $lock): int {
		if ($channel === self::CHANNEL_WEB) {
			// Watch only: the parent-facing channel is never slowed or shut.
			return $n >= $watch ? self::STAGE_WATCH : 0;
		}
		if ($n >= $lock) {
			return self::STAGE_LOCK;
		}
		return $n >= $slow ? self::STAGE_SLOW : ($n >= $watch ? self::STAGE_WATCH : 0);
	}

	private function stageFor(string $channel, int $n): int {
		if ($channel === self::CHANNEL_WEB) {
			return self::cappedStage($channel, $n, $this->num('activity_web_watch', 40), PHP_INT_MAX, PHP_INT_MAX);
		}
		return self::cappedStage($channel, $n, $this->num('activity_user_watch', 50), $this->num('activity_user_slow', 100), $this->num('activity_user_lock', 200));
	}

	/**
	 * A signed-in account is about to open one family's full record. Blocks when
	 * the account is shut, otherwise records the read and may raise the stage.
	 */
	public function enterUserRead(int $familyId, string $action): void {
		if (!$this->on()) {
			return;
		}
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null || $uid === '') {
			return;
		}
		$now = time();
		$lock = $this->activeLock(self::CHANNEL_USER, $uid);
		if ($lock !== null && (int)$lock['stage'] >= self::STAGE_LOCK) {
			throw new ApiException('Zu viele Familienzugriffe in kurzer Zeit. Das Team muss den Zugang unter Einstellungen wieder freigeben.', 429);
		}
		if ($lock !== null && (int)$lock['stage'] >= self::STAGE_SLOW) {
			$ms = min(5000, $this->num('activity_delay_ms', 800));
			if ($ms > 0) {
				usleep($ms * 1000);
			}
		}
		$this->record(self::CHANNEL_USER, $uid, $familyId, $action, $now);
	}

	/**
	 * The website returned one family's stored data. Only noted for the team's
	 * overview; the parent-facing website channel is never delayed or blocked, so
	 * a busy registration start — many returning families signing in with their
	 * code at once — stays fully usable. Each such read is a family proving it
	 * owns its own one family, so it is a weak signal anyway; real enforcement is
	 * on the per-account channel, which a registration wave never touches.
	 */
	public function enterWebRead(int $familyId, string $action): void {
		if (!$this->on() || $familyId <= 0) {
			return;
		}
		$this->record(self::CHANNEL_WEB, self::WEB_ACTOR, $familyId, $action, time());
	}

	private function record(string $channel, string $actor, int $familyId, string $action, int $now): void {
		if ($familyId <= 0) {
			return;
		}
		try {
			$ins = $this->db->getQueryBuilder();
			$ins->insert('lr_activity_reads')->values([
				'channel' => $ins->createNamedParameter($channel),
				'actor' => $ins->createNamedParameter($actor),
				'family_id' => $ins->createNamedParameter($familyId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
				'action' => $ins->createNamedParameter(substr($action, 0, 32)),
				'created_at' => $ins->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
			]);
			$ins->executeStatement();
			$this->evaluate($channel, $actor, $now);
			if (mt_rand(1, 50) === 1) {
				$this->prune($now);
			}
		} catch (\Throwable $e) {
			// Watching access must never break a registration or a family page.
			$this->logger->warning('Leiterrunde activity guard: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	/**
	 * Distinct families this source opened inside the window. Reads from before
	 * the team last re-opened this source do not count, so a clear really frees
	 * it instead of the old reads in the window locking it again at once.
	 */
	public function distinct(string $channel, string $actor, int $now): int {
		$since = max($now - $this->windowSeconds(), $this->lastClearedAt($channel, $actor));
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(DISTINCT `family_id`)'))
			->from('lr_activity_reads')
			->where($qb->expr()->eq('channel', $qb->createNamedParameter($channel)))
			->andWhere($qb->expr()->eq('actor', $qb->createNamedParameter($actor)))
			->andWhere($qb->expr()->gt('created_at', $qb->createNamedParameter($since, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$r = $qb->executeQuery();
		$n = (int)$r->fetchOne();
		$r->closeCursor();
		return $n;
	}

	/** When the team last re-opened this source (0 if never). */
	private function lastClearedAt(string $channel, string $actor): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('MAX(`cleared_at`)'))
			->from('lr_activity_locks')
			->where($qb->expr()->eq('channel', $qb->createNamedParameter($channel)))
			->andWhere($qb->expr()->eq('actor', $qb->createNamedParameter($actor)))
			->andWhere($qb->expr()->isNotNull('cleared_at'));
		$r = $qb->executeQuery();
		$v = (int)$r->fetchOne();
		$r->closeCursor();
		return $v;
	}

	private function evaluate(string $channel, string $actor, int $now): void {
		$n = $this->distinct($channel, $actor, $now);
		$stage = $this->stageFor($channel, $n);
		if ($stage < self::STAGE_WATCH) {
			return;
		}
		$lock = $this->activeLock($channel, $actor);
		if ($lock === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('lr_activity_locks')->values([
				'channel' => $qb->createNamedParameter($channel),
				'actor' => $qb->createNamedParameter($actor),
				'stage' => $qb->createNamedParameter($stage, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
				'hits' => $qb->createNamedParameter($n, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
				'created_at' => $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
		} else {
			$newStage = max((int)$lock['stage'], $stage);
			$qb = $this->db->getQueryBuilder();
			$qb->update('lr_activity_locks')
				->set('stage', $qb->createNamedParameter($newStage, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->set('hits', $qb->createNamedParameter(max((int)$lock['hits'], $n), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$lock['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
		if ($stage >= self::STAGE_SLOW) {
			$this->logger->warning(sprintf(
				'Leiterrunde activity guard: %s "%s" reached stage %d (%d families in %d min).',
				$channel, $actor, $stage, $n, $this->windowSeconds() / 60
			));
		}
	}

	/** @return array<string,mixed>|null */
	private function activeLock(string $channel, string $actor): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('lr_activity_locks')
			->where($qb->expr()->eq('channel', $qb->createNamedParameter($channel)))
			->andWhere($qb->expr()->eq('actor', $qb->createNamedParameter($actor)))
			->andWhere($qb->expr()->isNull('cleared_at'))
			->orderBy('id', 'DESC')->setMaxResults(1);
		$r = $qb->executeQuery();
		$row = $r->fetch();
		$r->closeCursor();
		return $row === false ? null : $row;
	}

	/** The team re-opens a shut account (or clears a flag). */
	public function clear(string $channel, string $actor, string $by, ?int $now = null): void {
		$now ??= time();
		$qb = $this->db->getQueryBuilder();
		$qb->update('lr_activity_locks')
			->set('cleared_at', $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->set('cleared_by', $qb->createNamedParameter(substr($by, 0, 64)))
			->where($qb->expr()->eq('channel', $qb->createNamedParameter($channel)))
			->andWhere($qb->expr()->eq('actor', $qb->createNamedParameter($actor)))
			->andWhere($qb->expr()->isNull('cleared_at'));
		$qb->executeStatement();
	}

	/**
	 * Current flags for the overview: each standing flag with its live count.
	 * @return array<int,array<string,mixed>>
	 */
	public function overview(?int $now = null): array {
		$now ??= time();
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('lr_activity_locks')
			->where($qb->expr()->isNull('cleared_at'))
			->orderBy('stage', 'DESC')->addOrderBy('updated_at', 'DESC');
		$r = $qb->executeQuery();
		$out = [];
		foreach ($r->fetchAll() as $row) {
			$out[] = [
				'channel' => $row['channel'],
				'actor' => $row['actor'],
				'stage' => (int)$row['stage'],
				'hits' => (int)$row['hits'],
				'current' => $this->distinct($row['channel'], $row['actor'], $now),
				'since' => (int)$row['created_at'],
				'updated_at' => (int)$row['updated_at'],
				'locked' => (int)$row['stage'] >= self::STAGE_LOCK,
			];
		}
		$r->closeCursor();
		return $out;
	}

	private function prune(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('lr_activity_reads')
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($now - self::PRUNE_AFTER, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
