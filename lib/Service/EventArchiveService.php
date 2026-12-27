<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Attendance;
use OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use Psr\Log\LoggerInterface;

/**
 * Archiving a finished event erases what was only needed to run it. What stays:
 * the event itself, costs and timeline, registrations without names (their
 * payment reference leads to the claim in Finances, which has to be kept by
 * law), the folders in Files with the photos, and one "was there" entry per team member and per child whose family
 * agreed to being stored. This cannot be undone.
 */
class EventArchiveService {
	private const LABEL = 'Archivierung';

	public function __construct(
		private EventMapper $events,
		private EventMilestoneMapper $milestones,
		private RegistrationMapper $registrations,
		private ChildMapper $children,
		private GuardianMapper $guardians,
		private EventTeamMapper $team,
		private AttendanceMapper $attendance,
		private PresaleAccessMapper $presaleAccess,
		private FamilyService $families,
		private KioskService $kiosk,
		private ScheduleService $schedule,
		private EventMailService $mails,
		private EventSyncService $sync,
		private ModuleConfigService $config,
		private EventFolderService $folders,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/* ---- The date, an entry of the timeline ---- */

	public function planned(int $eventId): ?EventMilestone {
		foreach ($this->milestones->findForEvent($eventId) as $m) {
			if ($m->getKind() === EventMilestoneService::ARCHIVE) {
				return $m;
			}
		}
		return null;
	}

	/** As long after the event as families without consent stay stored, but never at once. */
	public function suggestedDate(Event $event, string $today, int $notice = 14): string {
		$days = max(1, (int)$this->config->get('family_grace_days', '90'));
		return max(self::shift(self::lastDay($event), $days), self::shift($today, $notice));
	}

	public function plan(Event $event, string $date, string $today): EventMilestone {
		if (!FamilyService::isValidDate($date)) {
			throw new ApiException('Invalid date: %s', 422, ['due_date']);
		}
		if ($date <= self::lastDay($event) || $date <= $today) {
			throw new ApiException('The date for archiving must be in the future and after the event', 422);
		}
		$m = $this->planned($event->getId()) ?? new EventMilestone();
		$new = $m->getId() === null;
		$before = $m->getDueDate();
		$m->setEventId($event->getId());
		$m->setLabel(self::LABEL);
		$m->setKind(EventMilestoneService::ARCHIVE);
		$m->setDueDate($date);
		$m->setStatus('open');
		$m->setUpdatedAt(time());
		if ($new) {
			$m->setCreatedAt(time());
			$m = $this->milestones->insert($m);
		} else {
			$m = $this->milestones->update($m);
		}
		$this->audit->diff('event', $event->getId(), ['archive_date' => $new ? null : $before], ['archive_date' => $date]);
		return $m;
	}

	/**
	 * Dates for all events that have none. Events that ended long ago get a month,
	 * so that the team can still change the date or save something before.
	 * @return int number of events that got a date
	 */
	public function planExisting(string $today): int {
		$n = 0;
		foreach ($this->events->findAll(PHP_INT_MAX) as $event) {
			if ($this->planned($event->getId()) === null) {
				$this->plan($event, $this->suggestedDate($event, $today, 30), $today);
				$n++;
			}
		}
		return $n;
	}

	/** If the end of the event moves, the date for archiving moves along. */
	public function follow(Event $event, string $oldStart, ?string $oldEnd, string $today): void {
		$old = max($oldStart, (string)$oldEnd);
		$new = self::lastDay($event);
		$m = $old === $new ? null : $this->planned($event->getId());
		if ($m === null) {
			return;
		}
		$days = (int)(new \DateTimeImmutable($old))->diff(new \DateTimeImmutable($new))->format('%r%a');
		$m->setDueDate(max(self::shift($m->getDueDate(), $days), self::shift($today, 14)));
		$m->setUpdatedAt(time());
		$this->milestones->update($m);
	}

	/* ---- Archiving ---- */

	/** What would happen, and what stands in the way. Only numbers, no names. */
	public function status(Event $event, string $today): array {
		$regs = $this->registrations->findForEvent($event->getId());
		$active = array_filter($regs, static fn (Registration $r) => $r->getStatus() === 'active');
		return [
			'over' => self::lastDay($event) < $today,
			'pocket_money' => $this->kiosk->openBalances($event->getId()),
			'unpaid' => count($this->unpaid($event, $regs)),
			'participants' => count($active),
			'remembered' => count($this->rememberedChildren($active)),
			'planned' => $this->planned($event->getId())?->getDueDate(),
			'suggested' => $this->suggestedDate($event, $today),
		];
	}

	/** @param bool $unpaidOk the team knows that the contact details for open payments are erased, too */
	public function archive(int $id, bool $unpaidOk, string $today): Event {
		$published = null;
		$event = $this->events->locked($id, function () use ($id, $unpaidOk, $today, &$published) {
			$event = $this->events->find($id);
			$published = clone $event;
			if (self::lastDay($event) >= $today) {
				throw new ApiException('Only finished events can be archived', 422);
			}
			$regs = $this->registrations->findForEvent($id);
			$unpaid = count($this->unpaid($event, $regs));
			if ($unpaid > 0 && !$unpaidOk) {
				throw new ApiException('Registrations that are not paid yet: %s. Settle them first, because archiving erases the contact details.', 409, [(string)$unpaid]);
			}
			$this->kiosk->archiveForEvent($id); // refuses while a child still has pocket money
			$this->remember($event, $regs);
			$this->erase($event, $regs);
			return $this->close($this->folders->closeUpload($event));
		});
		$this->sync->announceDeletion($published);
		return $event;
	}

	/** Regular run. What cannot be archived yet stays open in the timeline and is tried again. */
	public function runDue(string $today): int {
		$n = 0;
		foreach ($this->milestones->findArchiveDue($today) as $m) {
			try {
				$this->archive($m->getEventId(), false, $today);
				$n++;
			} catch (\Throwable $e) {
				$this->logger->info('Leiterrunde: event {id} not archived: {error}', ['id' => $m->getEventId(), 'error' => $e instanceof ApiException ? $e->getMessage() : $e::class]);
			}
		}
		return $n;
	}

	/** @param Registration[] $regs */
	private function remember(Event $event, array $regs): void {
		$roles = [];
		foreach ($this->team->findForEvent($event->getId()) as $t) {
			$roles[$t->getPersonId()][] = trim((string)$t->getRole());
			$this->team->delete($t);
		}
		foreach ($roles as $personId => $names) {
			$a = self::entry($event);
			$a->setPersonId($personId);
			$role = implode(', ', array_unique(array_filter($names)));
			$a->setRole($role === '' ? null : mb_substr($role, 0, 200));
			$this->attendance->insert($a);
		}
		$active = array_filter($regs, static fn (Registration $r) => $r->getStatus() === 'active');
		foreach ($this->rememberedChildren($active) as $childId) {
			$a = self::entry($event);
			$a->setChildId($childId);
			$this->attendance->insert($a);
		}
	}

	private static function entry(Event $event): Attendance {
		$a = new Attendance();
		$a->setEventId($event->getId());
		$a->setTitle($event->getTitle());
		$a->setStartDate($event->getStartDate());
		return $a;
	}

	/**
	 * Children of families that agreed to being stored.
	 * @param Registration[] $regs
	 * @return list<int>
	 */
	private function rememberedChildren(array $regs): array {
		$children = $this->children->findByIds(self::ids($regs, 'getChildId'));
		$consent = [];
		foreach ($this->guardians->findByIds(self::ids($children, 'getGuardianId')) as $g) {
			$consent[$g->getId()] = $g->getConsent();
		}
		$out = [];
		foreach ($children as $c) {
			if ($consent[$c->getGuardianId()] ?? false) {
				$out[] = $c->getId();
			}
		}
		return $out;
	}

	/** @param Registration[] $regs */
	private function erase(Event $event, array $regs): void {
		$id = $event->getId();
		$childIds = self::ids($regs, 'getChildId');
		$guardianIds = self::ids($regs, 'getGuardianId');
		foreach ($regs as $r) {
			$r->setBookingId(null);
			$this->families->anonymizeRegistration($r);
		}
		// Families without consent were only stored for their events.
		$this->families->eraseUnneeded($childIds, $guardianIds);
		$this->presaleAccess->deleteForEvent($id);
		$this->mails->deleteForEvent($id);
		$this->schedule->forgetPersons($id);
	}

	private function close(Event $event): Event {
		$now = time();
		$event->setStatus(Event::STATUS_ARCHIVED);
		$event->setArchivedAt($now);
		$event->setRemoteId(null);
		$event->setSyncPending(false);
		$event->setLastSyncStatus(null);
		$event->setMailConfirmation(null);
		$event->setMailFields(null);
		$event->setContactEmail(null);
		$event->setKioskEnabled(0);
		$event->setUpdatedAt($now);
		$event = $this->events->update($event);
		$m = $this->planned($event->getId());
		$new = $m === null;
		$m ??= new EventMilestone();
		if ($new) {
			$m->setEventId($event->getId());
			$m->setLabel(self::LABEL);
			$m->setKind(EventMilestoneService::ARCHIVE);
			$m->setCreatedAt($now);
		}
		$m->setDueDate(date('Y-m-d', $now));
		$m->setStatus('done');
		$m->setUpdatedAt($now);
		$new ? $this->milestones->insert($m) : $this->milestones->update($m);
		$this->audit->diff('event', $event->getId(), null, ['_action' => 'archived']);
		return $event;
	}

	/**
	 * @param Registration[] $regs
	 * @return Registration[]
	 */
	private function unpaid(Event $event, array $regs): array {
		return array_filter($regs, static fn (Registration $r) => $r->getStatus() === 'active' && $r->getPaymentState() === 'open'
			&& RegistrationApprovalService::price($event, $r) > 0);
	}

	/** @return list<int> */
	private static function ids(array $rows, string $getter): array {
		return array_values(array_unique(array_filter(array_map(static fn ($r) => $r->$getter(), $rows))));
	}

	private static function lastDay(Event $e): string {
		return max($e->getStartDate(), (string)$e->getEndDate());
	}

	private static function shift(string $day, int $days): string {
		return (new \DateTimeImmutable($day))->modify(sprintf('%+d days', $days))->format('Y-m-d');
	}
}
