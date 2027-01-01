<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\KioskService;
use OCA\LeiterrundeVeranstaltungen\Service\ManualRegistrationService;
use OCA\LeiterrundeVeranstaltungen\Service\Reason;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationDetailsService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\TicketService;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class RegistrationsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private RegistrationMapper $mapper,
		private EventMapper $eventMapper,
		private RegistrationApprovalService $approval,
		private AuditService $audit,
		private ModuleRegistry $modules,
		private RegistrationDetailsService $details,
		private EventSyncService $sync,
		private KioskService $kiosk,
		private ManualRegistrationService $manual,
		private RegistrationAccessService $access,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(?int $event_id = null): JSONResponse {
		return $this->wrap(function () use ($event_id) {
			$this->perm->require('registrations.read');
			return $event_id === null
				? $this->details->rows($this->mapper->findAll(), $this->eventMapper->findAll())
				: $this->details->rows($this->mapper->findForEvent($event_id), [$this->eventMapper->find($event_id)]);
		});
	}

	/** What the form needs to know about memberships. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function manualOptions(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->manualEvent($id);
			return $this->manual->options();
		});
	}

	/**
	 * What manualCreate() would do, without storing anything. Registering
	 * includes entering a new family or child, so it does not need families.write;
	 * data that is already stored stays as it is.
	 */
	#[NoAdminRequired]
	public function manualPreview(int $id): JSONResponse {
		return $this->wrap(fn () => $this->manual->preview($this->manualEvent($id), $this->request->getParams(), $this->perm->has('presale.verify')));
	}

	#[NoAdminRequired]
	public function manualCreate(int $id): JSONResponse {
		return $this->wrap(fn () => $this->manual->register($this->manualEvent($id), ['by' => $this->perm->requireLoggedIn()->getUID()] + $this->request->getParams(), $this->perm->has('presale.verify')));
	}

	private function manualEvent(int $id): Event {
		foreach (['registrations.read', 'events.write', 'families.read'] as $cap) {
			$this->perm->require($cap);
		}
		return $this->eventMapper->find($id);
	}

	/**
	 * @param ?string $reason for the family, when the registration is cancelled or rejected
	 * @param bool $presale_override give someone a place who is not a verified member, although the pre-sale is on
	 * @param ?string $photo_consent what the family said later, see PhotoConsent
	 * @param bool $declined with status "cancelled": the team rejects a registration it never confirmed
	 */
	#[NoAdminRequired]
	public function update(int $id, ?string $status = null, ?string $payment_state = null, ?string $ticket_id = null,
		?string $reason = null, bool $presale_override = false, bool $declined = false, ?string $photo_consent = null): JSONResponse {
		return $this->wrap(function () use ($id, $status, $payment_state, $ticket_id, $reason, $presale_override, $declined, $photo_consent) {
			$this->perm->require('registrations.read');
			$this->perm->require('events.write');
			$r = $this->mapper->find($id);
			$this->access->requireDetails($r->getEventId());
			$reason = Reason::clean($reason);
			$before = $r->jsonSerialize();
			if ($status === 'active' && $r->getStatus() !== 'active' && !$presale_override
				&& $this->approval->heldByPresale($this->eventMapper->find($r->getEventId()), $r->getChildId())) {
				throw new ApiException('The pre-sale is still on, and this child is not a verified member', 409);
			}
			if ($status === 'cancelled' && $declined) {
				$this->perm->require('presale.verify');
				if (!in_array($r->getStatus(), ['pending', RegistrationApprovalService::WAITLISTED], true)) {
					throw new ApiException('Only registrations that are not confirmed yet can be rejected. Cancel it instead.', 409);
				}
			}
			if ($ticket_id !== null) {
				$event = $this->eventMapper->find($r->getEventId());
				$ticket = TicketService::find($event, $ticket_id);
				if ($ticket === null) {
					throw new ApiException('Unknown ticket type', 422);
				}
				$this->approval->applyTicket($r, $ticket);
				if ($r->getStatus() === 'active') {
					$this->approval->ensureObligation($event, $r);
				}
			}
			if ($status !== null) {
				if (!in_array($status, ['active', 'cancelled', 'pending'], true)) {
					throw new ApiException('Invalid status', 422);
				}
				if ($status !== $r->getStatus()) {
					$r->setDeclined($status === 'cancelled' && $declined ? 1 : 0);
				}
				if ($status === 'active') {
					$event = $this->eventMapper->find($r->getEventId());
					if ($r->getStatus() !== 'active') {
						$this->perm->require('presale.verify');
					}
					if ($r->getStatus() === RegistrationApprovalService::WAITLISTED && $this->approval->awaitsMembership($r)) {
						throw new ApiException('Decide on the membership first: the price depends on it', 422);
					}
					$r = $this->approval->activate($r, $event);
				} elseif ($status === 'cancelled' && $r->getStatus() !== 'cancelled' && $r->getPaymentState() !== 'paid') {
					$r = $this->approval->cancel($r, null, $reason); // drops the unpaid claim, reactivating brings it back
				} else {
					if ($status !== $r->getStatus()) {
						$r->setCancelReason($status === 'cancelled' ? $reason : null);
					}
					$r->setStatus($status);
				}
			}
			if ($payment_state !== null) {
				if (!in_array($payment_state, ['open', 'paid', 'waived'], true)) {
					throw new ApiException('Invalid payment status', 422);
				}
				$r->setPaymentState($payment_state);
			}
			if ($photo_consent !== null) {
				ConsentService::change($r, $photo_consent, $this->perm->requireLoggedIn()->getUID(), time());
			}
			$r->setUpdatedAt(time());
			$r = $this->mapper->update($r);
			$this->audit->diff('registration', $r->getId(), $before, Reason::withoutText($r->jsonSerialize()));
			$this->sync->announceRegistrations($r->getEventId());
			return $r->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('registrations.read');
			$this->perm->require('events.write');
			$r = $this->mapper->find($id);
			$this->access->requireDetails($r->getEventId());
			$this->kiosk->requirePaidOut([$r]);
			if ($r->getObligationId() !== null) {
				$provider = $this->modules->provider(IObligationProvider::class);
				$provider?->cancelIfUnpaid($r->getObligationId());
			}
			$this->mapper->delete($r);
			$this->audit->diff('registration', $id, null, ['_action' => 'deleted']);
			$this->sync->announceRegistrations($r->getEventId(), $r->getRemoteRegId());
			return ['ok' => true];
		});
	}
}
