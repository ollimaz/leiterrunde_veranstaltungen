<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service\Sync;

use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\Leiterrunde\Module\ISyncHandlerV2;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;

use OCA\Leiterrunde\Exception\ApiException;


class RegistrationSyncService implements ISyncHandlerV2 {
	public function __construct(
		private EventMapper $eventMapper,
		private RegistrationMapper $regMapper,
		private ModuleRegistry $modules,
		private FamilyService $families,
	) {
	}

	/**
	 * Handle inbound sync action. Returns local registration id.
	 * @throws ApiException
	 */
	public function handle(array $payload): int {
		$result = $this->handleV2($payload);
		return (int)($result['registration_id'] ?? 0);
	}

	/**
	 * @return array result data merged into the sync response body
	 * @throws ApiException
	 */
	public function handleV2(array $payload): array {
		$action = $payload['action'] ?? null;
		return match ($action) {
			'family_lookup' => $this->handleLookup($payload),
			'guardian_verify' => $this->handleVerify($payload),
			'registration', 'payment', 'cancel' => $this->handleRegistrationActions($action, $payload),
			default => throw new ApiException('unknown action', 400),
		};
	}

	private function handleLookup(array $payload): array {
		$lookup = $payload['lookup'] ?? null;
		if (!is_array($lookup)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		return $this->families->lookup(
			(string)($lookup['first_name'] ?? ''),
			(string)($lookup['last_name'] ?? ''),
			(string)($lookup['birthdate'] ?? ''),
		);
	}

	private function handleVerify(array $payload): array {
		$verify = $payload['verify'] ?? null;
		if (!is_array($verify)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$token = trim((string)($verify['merge_token'] ?? ''));
		if ($token === '') {
			throw new ApiException('missing merge token', 400);
		}
		$ids = $this->families->verifyMergeToken($token);
		if ($ids === null) {
			throw new ApiException('invalid or expired merge token', 403);
		}
		return $this->families->mergeGuardians(
			$ids['child_id'],
			$ids['provisional_guardian_id'],
			$ids['existing_guardian_id'],
		);
	}

	private function handleRegistrationActions(string $action, array $payload): array {
		$reg = $payload['registration'] ?? null;
		if (!is_array($reg)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$remoteRegId = isset($reg['id']) ? trim((string)$reg['id']) : '';
		if ($remoteRegId === '') {
			throw new ApiException('missing registration id', 400);
		}
		if (isset($reg['status']) && !in_array($reg['status'], ['active', 'cancelled'], true)) {
			throw new ApiException('invalid status', 400);
		}
		if (isset($reg['payment_state']) && !in_array($reg['payment_state'], ['open', 'paid', 'waived'], true)) {
			throw new ApiException('invalid payment_state', 400);
		}
		$event = isset($reg['event_id']) ? $this->eventMapper->findByRemoteId((string)$reg['event_id']) : null;
		if ($event === null) {
			throw new ApiException('unknown event', 404);
		}
		$existing = $this->regMapper->findByRemote($event->getId(), $remoteRegId);

		return match ($action) {
			'registration' => $this->upsertRegistration($event, $existing, $reg, $remoteRegId),
			'payment' => ['registration_id' => $this->handlePayment($event, $existing, $reg)],
			'cancel' => ['registration_id' => $this->handleCancel($event, $existing, $reg)],
			default => throw new ApiException('unknown action', 400),
		};
	}

	private function upsertRegistration($event, ?Registration $r, array $reg, ?string $remoteRegId): array {
		$family = ['child' => null, 'guardian' => null, 'email_match' => false, 'merge_token' => null];
		$isNew = $r === null;
		if ($isNew) {
			// Familienzuordnung nur beim Anlegen — Re-Syncs dürfen keine
			// Duplikate erzeugen oder bestehende Verknüpfungen ändern.
			$family = $this->families->resolveFamily($reg, $event->getEndDate() ?? $event->getStartDate(), time());
			$r = new Registration();
			$r->setEventId($event->getId());
			$r->setRemoteRegId($remoteRegId);
			$r->setCreatedAt(time());
		}
		if (isset($reg['name'])) $r->setName((string)$reg['name']);
		if (array_key_exists('email', $reg)) $r->setEmail($reg['email']);
		if (array_key_exists('phone', $reg)) $r->setPhone($reg['phone']);
		if (array_key_exists('data', $reg)) $r->setData(is_string($reg['data']) ? $reg['data'] : json_encode($reg['data']));
		if (isset($reg['status'])) $r->setStatus((string)$reg['status']);
		if (isset($reg['payment_state'])) $r->setPaymentState((string)$reg['payment_state']);
		if (isset($reg['payment_ref'])) $r->setPaymentRef((string)$reg['payment_ref']);
		if (isset($reg['updated_at'])) $r->setRemoteUpdatedAt(self::parseTimestamp($reg['updated_at']));
		if ($isNew && $family['child'] !== null) {
			$r->setChildId($family['child']->getId());
			$r->setGuardianId($family['guardian']->getId());
		}
		$r->setUpdatedAt(time());
		$r = $r->getId() === null ? $this->regMapper->insert($r) : $this->regMapper->update($r);

		if ($r->getStatus() === 'active' && $event->getFee() !== null && (float)$event->getFee() > 0) {
			$this->ensureObligation($event, $r);
		}
		return [
			'registration_id' => $r->getId(),
			'child_id' => $r->getChildId(),
			'guardian_id' => $r->getGuardianId(),
			'email_match' => $family['email_match'],
			'merge_token' => $family['merge_token'],
		];
	}

	private function ensureObligation($event, Registration $r): void {
		$provider = $this->modules->provider(IObligationProvider::class);
		if ($provider === null) {
			// Finanzen-Modul nicht aktiv: keine Zahlungsverpflichtung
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

	private function handlePayment($event, ?Registration $r, array $reg): int {
		if ($r === null) {
			throw new ApiException('unknown registration', 404);
		}
		if (isset($reg['payment_state'])) {
			$r->setPaymentState((string)$reg['payment_state']);
		}
		if (isset($reg['updated_at'])) $r->setRemoteUpdatedAt(self::parseTimestamp($reg['updated_at']));
		$r->setUpdatedAt(time());
		$this->regMapper->update($r);
		return $r->getId();
	}

	public static function parseTimestamp(mixed $v): ?int {
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v)) {
			$v = trim($v);
			if (is_numeric($v)) {
				return (int)$v;
			}
			$t = strtotime($v);
			return $t === false ? null : $t;
		}
		return null;
	}

	private function handleCancel($event, ?Registration $r, array $reg): int {
		if ($r === null) {
			throw new ApiException('unknown registration', 404);
		}
		$r->setStatus('cancelled');
		$r->setUpdatedAt(time());
		$this->regMapper->update($r);
		if ($r->getObligationId() !== null) {
			$provider = $this->modules->provider(IObligationProvider::class);
			$provider?->cancelIfUnpaid($r->getObligationId());
		}
		return $r->getId();
	}
}
