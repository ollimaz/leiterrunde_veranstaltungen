<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\KioskBooking;
use OCA\LeiterrundeVeranstaltungen\Db\KioskBookingMapper;
use OCA\LeiterrundeVeranstaltungen\Db\KioskLimit;
use OCA\LeiterrundeVeranstaltungen\Db\KioskLimitMapper;
use OCA\LeiterrundeVeranstaltungen\Db\KioskProduct;
use OCA\LeiterrundeVeranstaltungen\Db\KioskProductMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;

/**
 * Kiosk of an event: pocket money per registration, products, daily limits.
 *
 * It is the children's own money. So the balance is always the sum of the
 * bookings, bookings are only ever added, and everything that depends on a
 * balance or a limit runs while the event is locked. Two laptops that sell to
 * the same child at the same moment are served one after the other.
 * All amounts are cents.
 *
 * The till also works without a connection and sends its bookings later. Those
 * have already happened, so they are entered even if the balance or the limit
 * would not allow them any more. $offline then says when: [day, timestamp].
 */
class KioskService {
	/** 10,000 euros. Catches typing mistakes and keeps the sums far from any overflow. */
	private const MAX_AMOUNT = 1000000;
	private const MAX_PRODUCTS = 200;
	/** Length of the data URL. The browser makes photos much smaller than this. */
	private const MAX_PHOTO = 60000;
	private const MAX_QUANTITY = 99;

	public function __construct(
		private EventMapper $events,
		private RegistrationMapper $registrations,
		private KioskProductMapper $products,
		private KioskBookingMapper $bookings,
		private KioskLimitMapper $limits,
		private AuditService $audit,
	) {
	}

	/* ---- Reading ---- */

	/** Everything the till needs. */
	public function state(int $eventId, string $today): array {
		$event = $this->events->find($eventId);
		$balances = $this->bookings->balances($eventId);
		$spentByDay = $this->bookings->spentByDay($eventId);
		$spent = $spentByDay[$today] ?? [];
		$children = [];
		foreach ($this->registrations->findForEvent($eventId) as $r) {
			$id = $r->getId();
			$active = $r->getStatus() === 'active';
			if (!$active && ($balances[$id] ?? 0) === 0) {
				continue;
			}
			$children[] = [
				'id' => $id,
				'name' => $r->getName(),
				'active' => $active,
				'balance' => $balances[$id] ?? 0,
				'spent' => $spent[$id] ?? 0,
			];
		}
		$totals = $this->bookings->totals($eventId);
		return [
			'event_id' => $eventId,
			'title' => $event->getTitle(),
			// The laptop forgets the names a week after the event.
			'keep_until' => (new \DateTimeImmutable($event->getEndDate() ?: $event->getStartDate()))->modify('+7 days')->format('Y-m-d'),
			'enabled' => (bool)$event->getKioskEnabled(),
			'today' => $today,
			'start' => $event->getStartDate(),
			'end' => $event->getEndDate() ?: $event->getStartDate(),
			'spent_days' => (object)array_map(static fn (array $day) => (object)$day, $spentByDay),
			'daily_limit' => $event->getKioskDailyLimit(),
			// Laptops ask for the state every few seconds, so photos are only named here, see photos().
			'products' => array_map(static fn (KioskProduct $p) => ($p->hasPhoto() ? ['picture' => 'photo:' . $p->photoKey()] : []) + $p->jsonSerialize(), $this->products->findForEvent($eventId)),
			'children' => $children,
			'limits' => array_map(static fn (KioskLimit $l) => $l->jsonSerialize(), $this->limits->findFrom($eventId, min($today, $event->getStartDate()))),
			'recent' => $this->rows($this->bookings->findForEvent($eventId, null, 15)),
			'totals' => [
				'deposit' => $totals[KioskBooking::DEPOSIT] ?? 0,
				'payout' => -($totals[KioskBooking::PAYOUT] ?? 0),
				'purchase' => -($totals[KioskBooking::PURCHASE] ?? 0),
				'balance' => array_sum($totals),
			],
		];
	}

	/** @return array<string, string> the photos of the products, by their key */
	public function photos(int $eventId): array {
		$photos = [];
		foreach ($this->products->findForEvent($eventId) as $p) {
			if ($p->hasPhoto()) {
				$photos[$p->photoKey()] = (string)$p->getPicture();
			}
		}
		return $photos;
	}

	/** @return array{enabled: bool, daily_limit: ?int, products: list<array<string, mixed>>} with the photos */
	public function settings(int $eventId): array {
		$event = $this->events->find($eventId);
		return [
			'enabled' => (bool)$event->getKioskEnabled(),
			'daily_limit' => $event->getKioskDailyLimit(),
			'products' => array_map(static fn (KioskProduct $p) => $p->jsonSerialize(), $this->products->findForEvent($eventId)),
		];
	}

	/** @return list<array<string, mixed>> newest first */
	public function history(int $eventId, ?int $registrationId): array {
		$this->events->find($eventId);
		return $this->rows($this->bookings->findForEvent($eventId, $registrationId));
	}

	/** @param KioskBooking[] $bookings */
	private function rows(array $bookings): array {
		$reversed = $this->bookings->reversedAmong(array_map(static fn (KioskBooking $b) => $b->getId(), $bookings));
		return array_values(array_map(static function (KioskBooking $b) use ($reversed) {
			$row = $b->jsonSerialize();
			$row['items'] = $b->itemList();
			$row['reversed'] = in_array($b->getId(), $reversed, true);
			return $row;
		}, $bookings));
	}

	/* ---- Settings ---- */

	/** @param array<int, mixed> $products in the order of the till */
	public function configure(int $eventId, bool $enabled, ?int $dailyLimit, array $products): void {
		if ($dailyLimit !== null) {
			self::checkAmount($dailyLimit, 0);
		}
		if (count($products) > self::MAX_PRODUCTS) {
			throw new ApiException('Too many products', 422);
		}
		$wanted = [];
		foreach (array_values($products) as $p) {
			$name = is_array($p) && is_string($p['name'] ?? null) ? trim($p['name']) : '';
			if ($name === '' || mb_strlen($name) > 100) {
				throw new ApiException('Every product needs a name with at most 100 characters', 422);
			}
			$wanted[] = ['id' => (int)($p['id'] ?? 0), 'name' => $name, 'price' => self::checkAmount($p['price'] ?? null), 'active' => ($p['active'] ?? true) ? 1 : 0, 'picture' => self::checkPicture($p['picture'] ?? null)];
		}
		$this->events->locked($eventId, function () use ($eventId, $enabled, $dailyLimit, $wanted) {
			$event = $this->events->find($eventId);
			if (!$enabled && $event->getKioskEnabled() && array_filter($this->bookings->balances($eventId)) !== []) {
				throw new ApiException('Some children still have pocket money. Pay it out before you switch the kiosk off.', 422);
			}
			$known = [];
			foreach ($this->products->findForEvent($eventId) as $p) {
				$known[$p->getId()] = $p;
			}
			$before = ['kiosk_enabled' => $event->getKioskEnabled(), 'kiosk_daily_limit' => $event->getKioskDailyLimit(), 'kiosk_products' => self::priceList($known)];
			$stored = [];
			foreach ($wanted as $i => $w) {
				$p = $known[$w['id']] ?? new KioskProduct();
				unset($known[$w['id']]);
				$p->setEventId($eventId);
				$p->setName($w['name']);
				$p->setPrice($w['price']);
				$p->setActive($w['active']);
				$p->setPicture($w['picture']);
				$p->setPosition($i);
				$stored[] = $p->getId() === null ? $this->products->insert($p) : $this->products->update($p);
			}
			foreach ($known as $gone) {
				$this->products->delete($gone);
			}
			$event->setKioskEnabled($enabled ? 1 : 0);
			$event->setKioskDailyLimit($dailyLimit);
			$this->events->update($event);
			$this->audit->diff('event', $eventId, $before, ['kiosk_enabled' => $event->getKioskEnabled(), 'kiosk_daily_limit' => $dailyLimit, 'kiosk_products' => self::priceList($stored)]);
		});
	}

	private static function checkPicture(mixed $picture): ?string {
		if ($picture === null || $picture === '') {
			return null;
		}
		if (is_string($picture)) {
			$isEmoji = mb_strlen($picture) <= 8 && preg_match('/^[^\x00-\x7F]+$/u', $picture) === 1;
			$isPhoto = strlen($picture) <= self::MAX_PHOTO && preg_match('#^data:image/(jpeg|webp|png);base64,[A-Za-z0-9+/]+={0,2}$#D', $picture) === 1;
			if ($isEmoji || $isPhoto) {
				return $picture;
			}
		}
		throw new ApiException('This picture cannot be used', 422);
	}

	/** @param KioskProduct[] $products */
	private static function priceList(array $products): array {
		return array_values(array_map(static fn (KioskProduct $p) => [$p->getName(), $p->getPrice(), $p->getActive()], $products));
	}

	/* ---- Booking ---- */

	/**
	 * Sell something to one child.
	 * @param array<int, mixed> $items [{product_id, name, price, quantity}] as on the screen. Name and price only
	 *                                 count for bookings made offline, otherwise those of the product do.
	 * @param int $total the sum on the screen; if a price changed meanwhile, nothing is booked
	 * @param array{0: string, 1: int}|null $offline
	 * @param string|null $saleDay the day chosen at the till, today if empty. It must be a day of the event.
	 */
	public function purchase(int $eventId, int $registrationId, array $items, int $total, string $requestId, string $today, string $user, ?array $offline = null, ?string $saleDay = null): array {
		self::checkRequestId($requestId);
		// A day chosen at the till may be later than today, a wrong clock may not.
		self::checkOffline($offline, $offline !== null && $offline[0] === $saleDay && self::isEventDay($this->events->find($eventId), $saleDay) ? max($today, $saleDay) : $today);
		$today = $saleDay ?? $today;
		$wanted = [];
		$sent = [];
		foreach ($items as $i) {
			$id = is_array($i) ? (int)($i['product_id'] ?? 0) : 0;
			$quantity = is_array($i) ? (int)($i['quantity'] ?? 0) : 0;
			if ($id < 1 || $quantity < 1 || $quantity > self::MAX_QUANTITY || isset($wanted[$id])) {
				throw new ApiException('Invalid items', 422);
			}
			$wanted[$id] = $quantity;
			if ($offline !== null) {
				$name = is_string($i['name'] ?? null) ? trim($i['name']) : '';
				if ($name === '' || mb_strlen($name) > 100) {
					throw new ApiException('Invalid items', 422);
				}
				$sent[$id] = ['name' => $name, 'price' => self::checkAmount($i['price'] ?? null)];
			}
		}
		if ($wanted === []) {
			throw new ApiException('Please choose at least one product', 422);
		}
		ksort($wanted);
		return $this->events->locked($eventId, function () use ($eventId, $registrationId, $wanted, $sent, $total, $requestId, $today, $user, $offline) {
			$done = $this->bookings->findByRequest($requestId);
			if ($done !== []) {
				$booked = array_column($done[0]->itemList(), 'quantity', 'product_id');
				ksort($booked);
				if (count($done) !== 1 || $done[0]->getEventId() !== $eventId || $done[0]->getRegistrationId() !== $registrationId
					|| $done[0]->getKind() !== KioskBooking::PURCHASE || $booked !== $wanted) {
					throw self::alreadyBooked();
				}
				return $this->rows($done);
			}
			if ($offline !== null) {
				$this->child($eventId, $registrationId, false);
				$lines = [];
				foreach ($wanted as $id => $quantity) {
					$lines[] = ['product_id' => $id] + $sent[$id] + ['quantity' => $quantity];
				}
				if (array_sum(array_map(static fn (array $l) => $l['price'] * $l['quantity'], $lines)) !== $total) {
					throw new ApiException('Invalid items', 422);
				}
				return $this->rows([$this->book($eventId, $registrationId, KioskBooking::PURCHASE, -$total, $offline[0], $requestId, $user, $lines, null, $offline[1])]);
			}
			$event = $this->openEvent($eventId);
			if (!self::isEventDay($event, $today)) {
				throw new ApiException('The kiosk is only open on the days of the event', 422);
			}
			$r = $this->child($eventId, $registrationId, true);
			$products = [];
			foreach ($this->products->findForEvent($eventId) as $p) {
				$products[$p->getId()] = $p;
			}
			$sum = 0;
			$lines = [];
			foreach ($wanted as $id => $quantity) {
				$p = $products[$id] ?? null;
				if ($p === null || !$p->getActive()) {
					throw new ApiException('A product is not for sale any more. Please check the products.', 409);
				}
				$sum += $p->getPrice() * $quantity;
				$lines[] = ['product_id' => $id, 'name' => $p->getName(), 'price' => $p->getPrice(), 'quantity' => $quantity];
			}
			if ($sum !== $total) {
				throw new ApiException('A price has changed. Please check the products.', 409);
			}
			$balance = $this->bookings->balances($eventId)[$registrationId] ?? 0;
			if ($sum > $balance) {
				throw new ApiException('%1$s only has %2$s left.', 422, [$r->getName(), self::euros($balance)]);
			}
			$limit = $this->limitOn($event, $registrationId, $today);
			$left = $limit === null ? null : max(0, $limit - ($this->bookings->spentOn($eventId, $today)[$registrationId] ?? 0));
			if ($left !== null && $sum > $left) {
				throw new ApiException('Daily limit: %1$s may only spend %2$s more on this day.', 422, [$r->getName(), self::euros($left)]);
			}
			return $this->rows([$this->book($eventId, $registrationId, KioskBooking::PURCHASE, -$sum, $today, $requestId, $user, $lines)]);
		});
	}

	/**
	 * Pay in or pay out, for one or several children: all of them or none.
	 * @param array<int, mixed> $entries [{registration_id, amount}], amounts are positive
	 * @param array{0: string, 1: int}|null $offline
	 */
	public function move(int $eventId, string $kind, array $entries, string $requestId, string $today, string $user, ?array $offline = null): array {
		self::checkRequestId($requestId);
		self::checkOffline($offline, $today);
		if (!in_array($kind, [KioskBooking::DEPOSIT, KioskBooking::PAYOUT], true)) {
			throw new ApiException('Invalid booking', 422);
		}
		$wanted = [];
		foreach ($entries as $e) {
			$id = is_array($e) ? (int)($e['registration_id'] ?? 0) : 0;
			if ($id < 1 || isset($wanted[$id])) {
				throw new ApiException('Invalid booking', 422);
			}
			$wanted[$id] = self::checkAmount($e['amount'] ?? null) * ($kind === KioskBooking::PAYOUT ? -1 : 1);
		}
		if ($wanted === []) {
			throw new ApiException('Please select at least one child', 422);
		}
		ksort($wanted);
		return $this->events->locked($eventId, function () use ($eventId, $kind, $wanted, $requestId, $today, $user, $offline) {
			$done = $this->bookings->findByRequest($requestId);
			if ($done !== []) {
				$booked = [];
				foreach ($done as $b) {
					$booked[$b->getRegistrationId()] = $b->getAmount();
				}
				ksort($booked);
				if ($booked !== $wanted || $done[0]->getKind() !== $kind || $done[0]->getEventId() !== $eventId) {
					throw self::alreadyBooked();
				}
				return $this->rows($done);
			}
			if ($offline === null) {
				$this->openEvent($eventId);
			}
			$balances = $this->bookings->balances($eventId);
			$out = [];
			foreach ($wanted as $id => $amount) {
				$r = $this->child($eventId, $id, $offline === null && $kind === KioskBooking::DEPOSIT);
				$balance = $balances[$id] ?? 0;
				if ($offline === null && $balance + $amount < 0) {
					throw new ApiException('%1$s only has %2$s left.', 422, [$r->getName(), self::euros($balance)]);
				}
				if ($offline === null && $balance + $amount > self::MAX_AMOUNT) {
					throw new ApiException('Invalid amount', 422);
				}
				$out[] = $this->book($eventId, $id, $kind, $amount, $offline[0] ?? $today, $requestId, $user, [], null, $offline[1] ?? null);
			}
			return $this->rows($out);
		});
	}

	/**
	 * Take a booking back. A second attempt changes nothing. The booking is named
	 * by its request, because a till without a connection knows no other id.
	 * @param array{0: string, 1: int}|null $offline
	 */
	public function reverse(int $eventId, string $request, int $registrationId, bool $purchasesOnly, string $today, string $user, ?array $offline = null): array {
		self::checkRequestId($request);
		self::checkOffline($offline, $today);
		return $this->events->locked($eventId, function () use ($eventId, $request, $registrationId, $purchasesOnly, $user, $offline) {
			$b = null;
			foreach ($this->bookings->findByRequest($request) as $candidate) {
				if ($candidate->getRegistrationId() === $registrationId && $candidate->getEventId() === $eventId) {
					$b = $candidate;
				}
			}
			if ($b === null) {
				throw new ApiException('This booking cannot be taken back', 422);
			}
			if ($purchasesOnly && $b->getKind() !== KioskBooking::PURCHASE) {
				throw new ApiException('You may only take back purchases', 403);
			}
			$requestId = 'undo-' . $b->getId();
			$done = $this->bookings->findByRequest($requestId);
			if ($done !== []) {
				return $this->rows($done);
			}
			$balance = $this->bookings->balances($eventId)[$b->getRegistrationId()] ?? 0;
			if ($offline === null && $balance - $b->getAmount() < 0) {
				throw new ApiException('Part of this money is already spent. Take back the purchases first.', 422);
			}
			// Same day as the booking, so that the daily limit is free again.
			return $this->rows([$this->book($eventId, $b->getRegistrationId(), $b->getKind(), -$b->getAmount(), $b->getDay(), $requestId, $user, $b->itemList(), $b->getId(), $offline[1] ?? null)]);
		});
	}

	private function book(int $eventId, int $registrationId, string $kind, int $amount, string $day, string $requestId, string $user, array $items = [], ?int $reverses = null, ?int $offlineAt = null): KioskBooking {
		$b = new KioskBooking();
		$b->setEventId($eventId);
		$b->setRegistrationId($registrationId);
		$b->setKind($kind);
		$b->setAmount($amount);
		$b->setDay($day);
		$b->setItems($items === [] ? null : (string)json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		$b->setRequestId($requestId);
		$b->setReversesId($reverses);
		$b->setCreatedBy($user);
		$b->setCreatedAt(time());
		$b->setOfflineAt($offlineAt);
		return $this->bookings->insert($b);
	}

	/* ---- Limits ---- */

	/**
	 * Limit for one day, instead of the daily limit of the event.
	 * @param array<int, mixed> $registrationIds
	 * @param string $mode amount: up to $amount; none: no limit; usual: like on every other day
	 * @param bool $offline set at a till without a connection, so the day may be over by now
	 */
	public function setLimits(int $eventId, array $registrationIds, string $day, string $mode, ?int $amount, string $today, bool $offline = false): void {
		$ids = array_values(array_unique(array_map('intval', $registrationIds)));
		if ($ids === []) {
			throw new ApiException('Please select at least one child', 422);
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
		if ($date === false || $date->format('Y-m-d') !== $day || (!$offline && $day < $today)) {
			throw new ApiException('Please choose today or a later day', 422);
		}
		if (!in_array($mode, ['amount', 'none', 'usual'], true)) {
			throw new ApiException('Invalid limit', 422);
		}
		$value = $mode === 'amount' ? self::checkAmount($amount, 0) : null;
		$this->events->locked($eventId, function () use ($eventId, $ids, $day, $mode, $value, $offline) {
			$event = $offline ? $this->events->find($eventId) : $this->openEvent($eventId);
			if (!$offline && $mode !== 'usual' && !self::isEventDay($event, $day)) {
				throw new ApiException('The kiosk is only open on the days of the event', 422);
			}
			$existing = [];
			foreach ($this->limits->findFrom($eventId, $day) as $l) {
				if ($l->getDay() === $day) {
					$existing[$l->getRegistrationId()] = $l;
				}
			}
			$text = static fn (?int $cents) => $cents === null ? 'none' : (string)$cents;
			foreach ($ids as $id) {
				$this->child($eventId, $id, !$offline && $mode !== 'usual');
				$l = $existing[$id] ?? null;
				$before = $text($l === null ? $event->getKioskDailyLimit() : $l->getAmount());
				if ($mode === 'usual') {
					if ($l === null) {
						continue;
					}
					$this->limits->delete($l);
				} else {
					$new = $l === null;
					$l ??= new KioskLimit();
					$l->setEventId($eventId);
					$l->setRegistrationId($id);
					$l->setDay($day);
					$l->setAmount($value);
					$new ? $this->limits->insert($l) : $this->limits->update($l);
				}
				$this->audit->diff('registration', $id, ['kiosk_limit ' . $day => $before],
					['kiosk_limit ' . $day => $text($mode === 'usual' ? $event->getKioskDailyLimit() : $value)]);
			}
		});
	}

	private function limitOn(Event $event, int $registrationId, string $day): ?int {
		foreach ($this->limits->findFrom($event->getId(), $day) as $l) {
			if ($l->getRegistrationId() === $registrationId && $l->getDay() === $day) {
				return $l->getAmount();
			}
		}
		return $event->getKioskDailyLimit();
	}

	/* ---- Deleting ---- */

	/**
	 * Before a name disappears, the money must be back with the family.
	 * @param Registration[] $registrations
	 */
	public function requirePaidOut(array $registrations): void {
		$balances = [];
		foreach ($registrations as $r) {
			$balances[$r->getEventId()] ??= $this->bookings->balances($r->getEventId());
			if (($balances[$r->getEventId()][$r->getId()] ?? 0) !== 0) {
				throw new ApiException('%1$s still has %2$s pocket money. Pay it out first.', 422, [$r->getName(), self::euros($balances[$r->getEventId()][$r->getId()])]);
			}
		}
	}

	public function deleteForEvent(int $eventId): void {
		if (array_filter($this->bookings->balances($eventId)) !== []) {
			throw new ApiException('Some children still have pocket money. Pay it out before you delete the event.', 422);
		}
		$this->bookings->deleteForEvent($eventId);
		$this->limits->deleteForEvent($eventId);
		$this->products->deleteForEvent($eventId);
	}

	/** @return int children whose balance is not zero */
	public function openBalances(int $eventId): int {
		return count(array_filter($this->bookings->balances($eventId)));
	}

	public function archiveForEvent(int $eventId): void {
		if ($this->openBalances($eventId) > 0) {
			throw new ApiException('Some children still have pocket money. Pay it out before you archive the event.', 422);
		}
		$this->bookings->forgetRegistrations($eventId);
		$this->limits->deleteForEvent($eventId);
		$this->products->deleteForEvent($eventId);
	}

	/* ---- Checks ---- */

	private static function isEventDay(Event $event, string $day): bool {
		return preg_match('/^\d{4}-\d\d-\d\d$/D', $day) === 1 && $day >= $event->getStartDate() && $day <= ($event->getEndDate() ?: $event->getStartDate());
	}

	private function openEvent(int $eventId): Event {
		$event = $this->events->find($eventId);
		if (!$event->getKioskEnabled()) {
			throw new ApiException('The kiosk is switched off for this event', 422);
		}
		return $event;
	}

	private function child(int $eventId, int $registrationId, bool $mustTakePart): Registration {
		$r = $this->registrations->find($registrationId);
		if ($r->getEventId() !== $eventId) {
			throw new ApiException('Not found', 404);
		}
		if ($mustTakePart && $r->getStatus() !== 'active') {
			throw new ApiException('%s does not take part in this event. Only paying out is possible.', 422, [$r->getName()]);
		}
		return $r;
	}

	private static function checkAmount(mixed $cents, int $min = 1): int {
		if (!is_int($cents) || $cents < $min || $cents > self::MAX_AMOUNT) {
			throw new ApiException('Invalid amount', 422);
		}
		return $cents;
	}

	private static function checkRequestId(string $id): void {
		if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
			throw new ApiException('Invalid booking', 422);
		}
	}

	private static function checkOffline(?array $offline, string $today): void {
		if ($offline === null) {
			return;
		}
		[$day, $at] = $offline;
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
		// A day of tolerance for the clock and the time zone of the laptop.
		$latest = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
		if ($date === false || $date->format('Y-m-d') !== $day || $day > $latest || $at < 0 || $at > time() + 86400) {
			throw new ApiException('The clock of the laptop is wrong', 422);
		}
	}

	private static function alreadyBooked(): ApiException {
		return new ApiException('This was already booked, but with other contents. Please check the bookings.', 409);
	}

	private static function euros(int $cents): string {
		return number_format($cents / 100, 2, ',', '.') . ' €';
	}
}
