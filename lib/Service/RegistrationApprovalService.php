<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use Psr\Log\LoggerInterface;

class RegistrationApprovalService {
	/** Registered, but all places were taken. Holds no place and owes nothing. */
	public const WAITLISTED = 'waitlisted';

	public function __construct(
		private RegistrationMapper $regMapper,
		private EventMapper $eventMapper,
		private PresaleAccessMapper $accessMapper,
		private MembershipVerificationMapper $membershipMapper,
		private ModuleRegistry $modules,
		private AuditService $audit,
		private LoggerInterface $logger,
		private EventAccountService $account,
	) {
	}

	public function isPresaleActive(Event $event, ?int $now = null): bool {
		if (!$event->getPresaleEnabled() || $event->getPresaleUntil() === null) {
			return false;
		}
		$now ??= time();
		return $event->getPresaleUntil() >= date('Y-m-d', $now);
	}

	public function validAccess(Event $event, ?int $childId, ?int $now = null): ?PresaleAccess {
		if ($childId === null) {
			return null;
		}
		return $this->accessMapper->findActive($event->getId(), $childId, $now ?? time());
	}

	public function hasAccess(Event $event, ?int $childId, ?int $now = null): bool {
		if ($childId === null) {
			return false;
		}
		if ($this->validAccess($event, $childId, $now) !== null) {
			return true;
		}
		$membership = $this->membershipMapper->findForChild($childId);
		return $membership !== null && $membership->getStatus() === MembershipVerification::STATUS_VERIFIED;
	}

	/** During the pre-sale only verified members and the exceptions of the event get a place. */
	public function heldByPresale(Event $event, ?int $childId, ?int $now = null): bool {
		return $this->isPresaleActive($event, $now) && !$this->hasAccess($event, $childId, $now);
	}

	public function isVerifiedMember(?int $childId): bool {
		return $childId !== null
			&& $this->membershipMapper->findForChild($childId)?->getStatus() === MembershipVerification::STATUS_VERIFIED;
	}

	/** The member price is only final once the membership is confirmed. */
	public function awaitsMembership(Registration $r): bool {
		return $r->getTicketId() === TicketService::MEMBER && !$this->isVerifiedMember($r->getChildId());
	}

	/** Run $fn while the places of this event cannot change; events without a limit need no lock. */
	public function withPlaces(Event $event, callable $fn): mixed {
		return $event->getCapacity() === null ? $fn() : $this->eventMapper->locked($event->getId(), $fn);
	}

	/**
	 * Places taken in the eyes of $r (null: a registration that comes next).
	 * Confirmed registrations take a place. Pending ones do too, except during
	 * the pre-sale: there they wait behind the members and get what is left.
	 */
	private function takenPlaces(Event $event, ?Registration $r, ?int $now): int {
		$presale = $this->isPresaleActive($event, $now);
		$taken = 0;
		foreach ($this->regMapper->findForEvent($event->getId()) as $o) {
			$earlier = $r?->getId() === null || $o->getId() < $r->getId();
			if ($r?->getId() !== null && $o->getId() === $r->getId()) {
				continue;
			}
			if ($o->getStatus() === 'active' || ($o->getStatus() === 'pending' && !$presale && $earlier)) {
				$taken++;
			}
		}
		return $taken;
	}

	private function waitlistBefore(Event $event, ?Registration $r): bool {
		foreach ($this->regMapper->findForEvent($event->getId()) as $o) {
			if ($o->getStatus() === self::WAITLISTED && ($r?->getId() === null || $o->getId() < $r->getId())) {
				return true;
			}
		}
		return false;
	}

	/** A free place goes to nobody who registered after someone on the waiting list. */
	private function hasPlace(Event $event, Registration $r, ?int $now): bool {
		return $event->getCapacity() === null
			|| ($this->takenPlaces($event, $r, $now) < $event->getCapacity() && !$this->waitlistBefore($event, $r));
	}

	/**
	 * What the next registration would get, for the notice on the website.
	 * @return array{free: ?int, waitlist: bool} free is null without a limit
	 */
	public function places(Event $event, ?int $now = null): array {
		if ($event->getCapacity() === null) {
			return ['free' => null, 'waitlist' => false];
		}
		$free = $this->waitlistBefore($event, null) ? 0 : max(0, $event->getCapacity() - $this->takenPlaces($event, null, $now));
		return ['free' => $free, 'waitlist' => $free === 0];
	}

	/**
	 * New registrations are accepted between the configured start and a pause,
	 * unless registration is switched off.
	 * $acceptedAt is the moment the website took the registration: one that
	 * arrives late because of a retry still counts if it was made in time.
	 */
	public function isOpen(Event $event, int $acceptedAt): bool {
		if ($event->getRegStartAt() !== null && $acceptedAt < $event->getRegStartAt()) {
			return false;
		}
		foreach ([$event->getRegPausedAt(), $event->getRegOffAt()] as $stopped) {
			if ($stopped !== null && $acceptedAt >= $stopped) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Another child of the same family or booking is already registered.
	 * @param int[] $guardianIds records of the family
	 * @param int[] $childIds records of the child itself
	 */
	public function hasSibling(Event $event, array $guardianIds, ?string $bookingId, array $childIds, ?int $exceptId = null): bool {
		$rows = $bookingId === null ? [] : $this->regMapper->findForBooking($event->getId(), $bookingId);
		foreach ($guardianIds as $guardianId) {
			$rows = array_merge($rows, array_filter(
				$this->regMapper->findForGuardian($guardianId),
				static fn (Registration $r) => $r->getEventId() === $event->getId()
			));
		}
		foreach ($rows as $r) {
			if ($r->getStatus() !== 'cancelled' && ($exceptId === null || $r->getId() !== $exceptId)
				&& !in_array($r->getChildId(), $childIds, true)) {
				return true;
			}
		}
		return false;
	}

	/** Nobody is confirmed automatically: the team wants to do it, or the event still needs a bank account. */
	public function teamDecides(Event $event): bool {
		return $event->confirmsManually() || $this->account->blocks($event);
	}

	/** @param array{id: string, label: string, price: ?string} $ticket */
	public function applyTicket(Registration $r, array $ticket): void {
		$r->setTicketId($ticket['id']);
		$r->setTicketLabel($ticket['label'] === '' ? null : $ticket['label']);
		$r->setPrice($ticket['price']);
	}

	/** Price of this registration; older registrations without a ticket cost the event fee. */
	public static function price(Event $event, Registration $r): float {
		return (float)($r->getTicketId() !== null ? $r->getPrice() : $event->getFee());
	}

	/**
	 * A claimed membership was not confirmed: the member price no longer
	 * applies, the registration continues with the price it is entitled to.
	 * The website tells the family, together with the reason.
	 */
	public function membershipRejected(int $childId, ?string $reason = null, ?int $now = null): void {
		$now ??= time();
		foreach ($this->regMapper->findForChild($childId) as $r) {
			if (!in_array($r->getStatus(), ['pending', self::WAITLISTED], true)) {
				continue;
			}
			try {
				$event = $this->eventMapper->find($r->getEventId());
			} catch (\Throwable) {
				continue;
			}
			$before = $r->jsonSerialize();
			$r->setMemberRejectedAt($now);
			$r->setMemberRejectReason($reason);
			$paidLess = $r->getTicketId() === TicketService::MEMBER;
			if ($paidLess) {
				$ticket = $this->hasSibling($event, array_filter([$r->getGuardianId()]), $r->getBookingId(), [$childId], $r->getId())
					? TicketService::find($event, TicketService::SIBLING) : null;
				$this->applyTicket($r, $ticket ?? TicketService::find($event, TicketService::REGULAR));
			}
			$r->setUpdatedAt(time());
			$r = $this->regMapper->update($r);
			if ($paidLess && $r->getStatus() === 'pending' && $this->statusForNewRegistration($event, $childId) === 'active') {
				$r = $this->admit($r, $event);
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'membership_rejected']);
		}
	}

	public function statusForNewRegistration(Event $event, ?int $childId, ?int $now = null): string {
		if (!$this->teamDecides($event) && (!$this->isPresaleActive($event, $now) || $this->hasAccess($event, $childId, $now))) {
			return 'active';
		}
		return 'pending';
	}

	/**
	 * Apply the remote lifecycle state without letting the form bypass the
	 * server-side pre-sale decision or the number of places. Call it within
	 * withPlaces(), together with storing the registration.
	 */
	public function applySyncStatus(Registration $r, Event $event, ?string $incomingStatus, bool $isNew, ?int $now = null): void {
		if ($isNew) {
			$r->setStatus($this->awaitsMembership($r) ? 'pending' : $this->statusForNewRegistration($event, $r->getChildId(), $now));
			if (!$this->hasPlace($event, $r, $now)) {
				$r->setStatus(self::WAITLISTED);
			}
			return;
		}
		if ($incomingStatus === 'cancelled') {
			$r->setStatus('cancelled');
			return;
		}
		if ($incomingStatus === 'active' && !in_array($r->getStatus(), ['active', self::WAITLISTED], true)) {
			if ($this->teamDecides($event) || $r->getStatus() === 'pending' && ($this->awaitsMembership($r)
				|| ($this->isPresaleActive($event, $now) && !$this->hasAccess($event, $r->getChildId(), $now)))) {
				$r->setStatus($r->getStatus() === 'pending' || $this->hasPlace($event, $r, $now) ? 'pending' : self::WAITLISTED);
				return;
			}
			$r->setStatus($this->hasPlace($event, $r, $now) ? 'active' : self::WAITLISTED);
		}
	}

	/** Confirm a pending registration if there is still a place, otherwise put it on the waiting list. */
	private function admit(Registration $r, Event $event, ?int $now = null): Registration {
		return $this->withPlaces($event, function () use ($r, $event, $now): Registration {
			if ($this->hasPlace($event, $r, $now)) {
				return $this->activate($r, $event);
			}
			$r->setStatus(self::WAITLISTED);
			$r->setUpdatedAt(time());
			return $this->regMapper->update($r);
		});
	}

	/** @return int[] registration ids; none if the membership ended in the meantime */
	public function activateIfMember(int $childId): array {
		return $this->isVerifiedMember($childId) ? $this->activatePendingForChildGlobal($childId) : [];
	}

	/** @return int[] registration ids activated for a globally verified child across all events */
	public function activatePendingForChildGlobal(int $childId): array {
		$ids = [];
		foreach ($this->regMapper->findForChild($childId) as $r) {
			if ($r->getMemberRejectedAt() !== null) {
				// Decided again: the family must not hear of the rejection any more.
				$r->setMemberRejectedAt(null);
				$r->setMemberRejectReason(null);
				$r->setUpdatedAt(time());
				$r = $this->regMapper->update($r);
			}
			if ($r->getStatus() !== 'pending') {
				continue;
			}
			try {
				$event = $this->eventMapper->find($r->getEventId());
			} catch (\Throwable) {
				continue;
			}
			if ($this->teamDecides($event)) {
				continue;
			}
			$before = $r->jsonSerialize();
			try {
				$r = $this->admit($r, $event);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde membership activation failed for registration {id}', [
					'id' => $r->getId(),
					'exception' => $e::class,
				]);
				continue;
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'membership_verified']);
			if ($r->getStatus() === 'active') {
				$ids[] = $r->getId();
			}
		}
		return $ids;
	}

	/** @return int[] registration ids activated for a newly verified child */
	public function activatePendingForChild(Event $event, int $childId): array {
		$ids = [];
		foreach ($this->teamDecides($event) ? [] : $this->regMapper->findForEvent($event->getId()) as $r) {
			if ($r->getChildId() !== $childId || $r->getStatus() !== 'pending' || $this->awaitsMembership($r)) {
				continue;
			}
			$before = $r->jsonSerialize();
			$r = $this->admit($r, $event);
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'presale_verified']);
			if ($r->getStatus() === 'active') {
				$ids[] = $r->getId();
			}
		}
		return $ids;
	}

	/** Confirm without looking at the places: the team decides who moves up. */
	public function activate(Registration $r, Event $event): Registration {
		if ($r->getStatus() !== 'active') {
			$this->account->require($event);
		}
		$this->ensureObligation($event, $r);
		if ($r->getStatus() !== 'active') {
			$r->setStatus('active');
			$r->setCancelReason(null);
			$r->setDeclined(0);
			$r->setUpdatedAt(time());
			$r = $this->regMapper->update($r);
		}
		return $r;
	}

	/** @return int[] registration ids activated because their pre-sale ended */
	public function approveDue(?int $now = null): array {
		$now ??= time();
		$ids = [];
		foreach ($this->regMapper->findPendingDue(date('Y-m-d', $now)) as $r) {
			try {
				$event = $this->eventMapper->find($r->getEventId());
			} catch (\Throwable) {
				continue;
			}
			if ($this->teamDecides($event) || ($event->getRemoteId() !== null && $event->getSyncPending())) {
				continue;
			}
			$before = $r->jsonSerialize();
			try {
				$r = $this->admit($r, $event, $now);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde auto-approval failed for registration {id}', [
					'id' => $r->getId(),
					'exception' => $e::class,
				]);
				continue;
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => $r->getStatus() === 'active' ? 'auto_approved' : 'waitlisted']);
			if ($r->getStatus() === 'active') {
				$ids[] = $r->getId();
			}
		}
		return $ids;
	}

	/**
	 * Confirm whoever only waited for the bank account, members during the pre-sale included. The website
	 * has to know the account first, because it writes the confirmation.
	 * @return int[] registration ids activated
	 */
	public function approveWaiting(Event $event, ?int $now = null): array {
		if ($this->teamDecides($event) || ($event->getRemoteId() !== null && $event->getSyncPending())) {
			return [];
		}
		$ids = [];
		$regs = $this->regMapper->findForEvent($event->getId());
		usort($regs, static fn (Registration $a, Registration $b) => $a->getId() <=> $b->getId()); // first come, first served
		foreach ($regs as $r) {
			if ($r->getStatus() !== 'pending' || $this->awaitsMembership($r) || $this->statusForNewRegistration($event, $r->getChildId(), $now) !== 'active') {
				continue;
			}
			$before = $r->jsonSerialize();
			$r = $this->admit($r, $event, $now);
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => $r->getStatus() === 'active' ? 'auto_approved' : 'waitlisted']);
			if ($r->getStatus() === 'active') {
				$ids[] = $r->getId();
			}
		}
		return $ids;
	}

	/** @return int[] the same for all events that are not over */
	public function approveAllWaiting(): array {
		$ids = [];
		foreach ($this->eventMapper->findAll() as $event) {
			if ($event->getStatus() === 'cancelled' || EventArchiveService::lastDay($event) < date('Y-m-d')) {
				continue;
			}
			try {
				array_push($ids, ...$this->approveWaiting($event));
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde auto-approval failed for event {id}', ['id' => $event->getId(), 'exception' => $e::class]);
			}
		}
		return $ids;
	}

	/** Cancel a registration and drop its unpaid payment claim. */
	public function cancel(Registration $r, ?int $now = null, ?string $reason = null): Registration {
		$r->setStatus('cancelled');
		$r->setCancelReason($reason);
		$r->setUpdatedAt($now ?? time());
		$r = $this->regMapper->update($r);
		if ($r->getObligationId() !== null) {
			$this->modules->provider(IObligationProvider::class)?->cancelIfUnpaid($r->getObligationId());
		}
		return $r;
	}

	/** Create the payment claim or adjust an unpaid one; free registrations have none. */
	public function ensureObligation(Event $event, Registration $r): void {
		$provider = $this->modules->provider(IObligationProvider::class);
		if ($provider === null) {
			return;
		}
		$price = self::price($event, $r);
		if ($price <= 0) {
			if ($r->getObligationId() !== null) {
				$provider->cancelIfUnpaid($r->getObligationId());
			}
			return;
		}
		$ref = $r->getPaymentRef();
		if ($ref === null || $ref === '') {
			$ref = 'EVT' . $event->getId() . '-REG' . $r->getRemoteRegId();
			$r->setPaymentRef($ref);
			$this->regMapper->update($r);
		}
		$oblId = $provider->ensure(
			$ref, $r->getName(), 'Teilnahmebeitrag: ' . $event->getTitle(),
			number_format($price, 2, '.', ''),
			$event->getRegDeadline() ?? $event->getStartDate(),
			$r->getId(), null
		);
		if ($r->getObligationId() !== $oblId) {
			$r->setObligationId($oblId);
			$this->regMapper->update($r);
		}
	}
}
