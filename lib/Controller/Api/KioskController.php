<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Service\KioskService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IDateTimeZone;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Kiosk of an event. kiosk.sell: see names and balances, sell, take back
 * purchases. kiosk.manage: pay in and out, limits, take back everything.
 */
class KioskController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private KioskService $kiosk,
		private IDateTimeZone $timeZone,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	/** The day where the user is, by the clock of the server: a laptop with a wrong clock changes nothing. */
	private function today(): string {
		return (new \DateTimeImmutable('now', $this->timeZone->getTimeZone()))->format('Y-m-d');
	}

	private function user(): string {
		return (string)$this->perm->requireLoggedIn()->getUID();
	}

	/** Set if the till had no connection when it happened. */
	private static function offline(?string $day, ?int $sold_at): ?array {
		return $day === null || $sold_at === null ? null : [$day, $sold_at];
	}

	#[NoAdminRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('kiosk.sell');
			return $this->kiosk->state($id, $this->today()) + ['may_manage' => $this->perm->has('kiosk.manage')];
		});
	}

	#[NoAdminRequired]
	public function photos(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('kiosk.sell');
			return (object)$this->kiosk->photos($id);
		});
	}

	#[NoAdminRequired]
	public function settings(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			return $this->kiosk->settings($id);
		});
	}

	#[NoAdminRequired]
	public function configure(int $id, bool $enabled, ?int $daily_limit = null, array $products = []): JSONResponse {
		return $this->wrap(function () use ($id, $enabled, $daily_limit, $products) {
			$this->perm->require('events.write');
			$this->kiosk->configure($id, $enabled, $daily_limit, $products);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function bookings(int $id, ?int $registration_id = null): JSONResponse {
		return $this->wrap(function () use ($id, $registration_id) {
			$this->perm->require('kiosk.sell');
			return $this->kiosk->history($id, $registration_id);
		});
	}

	#[NoAdminRequired]
	public function purchase(int $id, int $registration_id, array $items, int $total, string $request_id, ?string $day = null, ?int $sold_at = null, ?string $sale_day = null): JSONResponse {
		return $this->wrap(function () use ($id, $registration_id, $items, $total, $request_id, $day, $sold_at, $sale_day) {
			$this->perm->require('kiosk.sell');
			return $this->kiosk->purchase($id, $registration_id, $items, $total, $request_id, $this->today(), $this->user(), self::offline($day, $sold_at), $sale_day);
		});
	}

	#[NoAdminRequired]
	public function move(int $id, string $kind, array $entries, string $request_id, ?string $day = null, ?int $sold_at = null): JSONResponse {
		return $this->wrap(function () use ($id, $kind, $entries, $request_id, $day, $sold_at) {
			$this->perm->require('kiosk.manage');
			return $this->kiosk->move($id, $kind, $entries, $request_id, $this->today(), $this->user(), self::offline($day, $sold_at));
		});
	}

	#[NoAdminRequired]
	public function reverse(int $id, string $request_id, int $registration_id, ?string $day = null, ?int $sold_at = null): JSONResponse {
		return $this->wrap(function () use ($id, $request_id, $registration_id, $day, $sold_at) {
			$this->perm->require('kiosk.sell');
			return $this->kiosk->reverse($id, $request_id, $registration_id, !$this->perm->has('kiosk.manage'), $this->today(), $this->user(), self::offline($day, $sold_at));
		});
	}

	#[NoAdminRequired]
	public function limits(int $id, array $registration_ids, string $day, string $mode, ?int $amount = null, bool $offline = false): JSONResponse {
		return $this->wrap(function () use ($id, $registration_ids, $day, $mode, $amount, $offline) {
			$this->perm->require('kiosk.manage');
			$this->kiosk->setLimits($id, $registration_ids, $day, $mode, $amount, $this->today(), $offline);
			return ['ok' => true];
		});
	}
}
