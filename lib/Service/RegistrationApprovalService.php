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
			$r->setStatus($this->statusForNewRegistration($event, $r->getChildId(), $now));
			return;
		}
		if ($incomingStatus === 'cancelled') {
			$r->setStatus('cancelled');
			return;
		}
		if ($incomingStatus === 'active') {
			if ($r->getStatus() === 'pending' && $this->isPresaleActive($event, $now) && !$this->hasAccess($event, $r->getChildId(), $now)) {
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
			if ($r->getChildId() !== $childId || $r->getStatus() !== 'pending') {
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
		if ($event->getFee() !== null && (float)$event->getFee() > 0) {
			$this->ensureObligation($event, $r);
		}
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

	public function ensureObligation(Event $event, Registration $r): void {
		$provider = $this->modules->provider(IObligationProvider::class);
		if ($provider === null) {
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
			number_format((float)$event->getFee(), 2, '.', ''),
			$event->getRegDeadline() ?? $event->getStartDate(),
			$r->getId(), null
		);
		if ($r->getObligationId() !== $oblId) {
			$r->setObligationId($oblId);
			$this->regMapper->update($r);
		}
	}
}
