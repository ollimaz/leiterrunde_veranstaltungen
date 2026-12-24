<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccess;
use OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\PresaleAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class PresaleController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $eventMapper,
		private ChildMapper $childMapper,
		private PresaleAccessMapper $accessMapper,
		private RegistrationMapper $registrationMapper,
		private PresaleAccessService $accessService,
		private EventSyncService $sync,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('presale.verify');
			$event = $this->eventMapper->find($id);
			return [
				'event' => [
					'id' => $event->getId(),
					'presale_enabled' => $event->getPresaleEnabled(),
					'presale_until' => $event->getPresaleUntil(),
					'verification_valid_days' => $event->getVerificationValidDays(),
				],
				'access' => array_map(fn ($row) => $this->serializeAccess($row), $this->accessMapper->findForEvent($id)),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function candidates(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('presale.verify');
			$this->eventMapper->find($id);
			$activeChildIds = [];
			foreach ($this->registrationMapper->findForEvent($id) as $reg) {
				if ($reg->getStatus() === 'active' && $reg->getChildId() !== null) {
					$activeChildIds[$reg->getChildId()] = true;
				}
			}
			$candidates = $this->childMapper->findPresaleCandidates(time());
			return array_map(static fn ($c) => [
				'id' => $c->getId(),
				'name' => trim($c->getFirstName() . ' ' . $c->getLastName()),
				'birthdate' => $c->getBirthdate(),
				'link_state' => $c->getLinkState(),
				'has_active_registration' => isset($activeChildIds[$c->getId()]),
			], $candidates);
		});
	}

	#[NoAdminRequired]
	public function grant(int $id, int $child_id): JSONResponse {
		return $this->wrap(function () use ($id, $child_id) {
			$this->perm->require('presale.verify');
			$actor = $this->perm->requireLoggedIn()->getUID();
			$params = $this->request->getParams();
			$expiresAt = array_key_exists('expires_at', $params) ? self::parseExpiresAt($params['expires_at']) : null;
			$row = $this->accessService->grant($id, $child_id, $expiresAt, $actor);
			$this->sync->announceRegistrations();
			return $this->serializeAccess($row);
		});
	}

	#[NoAdminRequired]
	public function revoke(int $id, int $access_id): JSONResponse {
		return $this->wrap(function () use ($id, $access_id) {
			$this->perm->require('presale.verify');
			$row = $this->accessMapper->find($access_id);
			if ($row->getEventId() !== $id) {
				throw new ApiException('Not found', 404);
			}
			$actor = $this->perm->requireLoggedIn()->getUID();
			return $this->serializeAccess($this->accessService->revoke($row, $actor));
		});
	}

	private function serializeAccess(PresaleAccess $row): array {
		$out = $row->jsonSerialize();
		$out['effective_state'] = $this->accessService->effectiveState($row);
		try {
			$child = $this->childMapper->find($row->getChildId());
			$out['child_name'] = trim($child->getFirstName() . ' ' . $child->getLastName());
			$out['birthdate'] = $child->getBirthdate();
		} catch (\Throwable) {
			$out['child_name'] = null;
			$out['birthdate'] = null;
		}
		return $out;
	}

	private static function parseExpiresAt(mixed $value): ?int {
		if ($value === null || $value === '') {
			return null;
		}
		if (is_int($value)) {
			return $value;
		}
		if (!is_string($value) && !is_numeric($value)) {
			throw new ApiException('Invalid verification expiry', 422);
		}
		$v = trim((string)$value);
		if (ctype_digit($v)) {
			return (int)$v;
		}
		if (\DateTimeImmutable::createFromFormat('!Y-m-d', $v) !== false) {
			$ts = strtotime($v . ' 23:59:59');
			if ($ts !== false) {
				return $ts;
			}
		}
		throw new ApiException('Invalid verification expiry', 422);
	}
}
