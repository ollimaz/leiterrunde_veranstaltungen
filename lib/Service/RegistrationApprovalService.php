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
	public function __construct(
		private RegistrationMapper $regMapper,
		private EventMapper $eventMapper,
		private PresaleAccessMapper $accessMapper,
		private MembershipVerificationMapper $membershipMapper,
		private ModuleRegistry $modules,
		private AuditService $audit,
		private LoggerInterface $logger,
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

	public function isVerifiedMember(?int $childId): bool {
		return $childId !== null
			&& $this->membershipMapper->findForChild($childId)?->getStatus() === MembershipVerification::STATUS_VERIFIED;
	}

	/** The member price is only final once the membership is confirmed. */
	public function awaitsMembership(Registration $r): bool {
		return $r->getTicketId() === TicketService::MEMBER && !$this->isVerifiedMember($r->getChildId());
	}

	/**
	 * New registrations are accepted between the configured start and a pause.
	 * $acceptedAt is the moment the website took the registration: one that
	 * arrives late because of a retry still counts if it was made in time.
	 */
	public function isOpen(Event $event, int $acceptedAt): bool {
		if ($event->getRegStartAt() !== null && $acceptedAt < $event->getRegStartAt()) {
			return false;
		}
		return $event->getRegPausedAt() === null || $acceptedAt < $event->getRegPausedAt();
	}

	/** Another child of the same family or booking already has a place. */
	public function hasSibling(Event $event, ?int $guardianId, ?string $bookingId, ?int $childId, ?int $exceptId = null): bool {
		$rows = $bookingId === null ? [] : $this->regMapper->findForBooking($event->getId(), $bookingId);
		if ($guardianId !== null) {
			$rows = array_merge($rows, array_filter(
				$this->regMapper->findForGuardian($guardianId),
				static fn (Registration $r) => $r->getEventId() === $event->getId()
			));
		}
		foreach ($rows as $r) {
			if ($r->getStatus() !== 'cancelled' && ($exceptId === null || $r->getId() !== $exceptId)
				&& ($childId === null || $r->getChildId() !== $childId)) {
				return true;
			}
		}
		return false;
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
	 */
	public function membershipRejected(int $childId): void {
		foreach ($this->regMapper->findForChild($childId) as $r) {
			if ($r->getStatus() !== 'pending' || $r->getTicketId() !== TicketService::MEMBER) {
				continue;
			}
			try {
				$event = $this->eventMapper->find($r->getEventId());
			} catch (\Throwable) {
				continue;
			}
			$before = $r->jsonSerialize();
			$ticket = $this->hasSibling($event, $r->getGuardianId(), $r->getBookingId(), $childId, $r->getId())
				? TicketService::find($event, TicketService::SIBLING) : null;
			$this->applyTicket($r, $ticket ?? TicketService::find($event, TicketService::REGULAR));
			$r->setUpdatedAt(time());
			$r = $this->regMapper->update($r);
			if ($this->statusForNewRegistration($event, $childId) === 'active') {
				$r = $this->activate($r, $event);
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'membership_rejected']);
		}
	}

	public function statusForNewRegistration(Event $event, ?int $childId, ?int $now = null): string {
		if (!$this->isPresaleActive($event, $now) || $this->hasAccess($event, $childId, $now)) {
			return 'active';
		}
		return 'pending';
	}

	/**
	 * Apply the remote lifecycle state without letting the form bypass the
	 * server-side pre-sale decision.
	 */
	public function applySyncStatus(Registration $r, Event $event, ?string $incomingStatus, bool $isNew, ?int $now = null): void {
		if ($isNew) {
			$r->setStatus($this->awaitsMembership($r) ? 'pending' : $this->statusForNewRegistration($event, $r->getChildId(), $now));
			return;
		}
		if ($incomingStatus === 'cancelled') {
			$r->setStatus('cancelled');
			return;
		}
		if ($incomingStatus === 'active') {
			if ($r->getStatus() === 'pending' && ($this->awaitsMembership($r)
				|| ($this->isPresaleActive($event, $now) && !$this->hasAccess($event, $r->getChildId(), $now)))) {
				$r->setStatus('pending');
				return;
			}
			$r->setStatus('active');
		}
	}

	/** @return int[] registration ids activated for a globally verified child across all events */
	public function activatePendingForChildGlobal(int $childId): array {
		$ids = [];
		foreach ($this->regMapper->findForChild($childId) as $r) {
			if ($r->getStatus() !== 'pending') {
				continue;
			}
			try {
				$event = $this->eventMapper->find($r->getEventId());
			} catch (\Throwable) {
				continue;
			}
			$before = $r->jsonSerialize();
			try {
				$r = $this->activate($r, $event);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde membership activation failed for registration {id}', [
					'id' => $r->getId(),
					'exception' => $e::class,
				]);
				continue;
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'membership_verified']);
			$ids[] = $r->getId();
		}
		return $ids;
	}

	/** @return int[] registration ids activated for a newly verified child */
	public function activatePendingForChild(Event $event, int $childId): array {
		$ids = [];
		foreach ($this->regMapper->findForEvent($event->getId()) as $r) {
			if ($r->getChildId() !== $childId || $r->getStatus() !== 'pending' || $this->awaitsMembership($r)) {
				continue;
			}
			$before = $r->jsonSerialize();
			$r = $this->activate($r, $event);
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'presale_verified']);
			$ids[] = $r->getId();
		}
		return $ids;
	}

	public function activate(Registration $r, Event $event): Registration {
		$this->ensureObligation($event, $r);
		if ($r->getStatus() !== 'active') {
			$r->setStatus('active');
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
			$before = $r->jsonSerialize();
			try {
				$r = $this->activate($r, $event);
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde auto-approval failed for registration {id}', [
					'id' => $r->getId(),
					'exception' => $e::class,
				]);
				continue;
			}
			$this->audit->diff('registration', $r->getId(), $before, ['_action' => 'auto_approved']);
			$ids[] = $r->getId();
		}
		return $ids;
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
