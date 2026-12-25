<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * One movement on the pocket money of a child. Bookings are never changed or
 * deleted: a mistake is taken back by a second booking of the same kind with
 * the opposite amount, which names the first one in reverses_id.
 *
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method int getRegistrationId()
 * @method void setRegistrationId(int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method int getAmount()
 * @method void setAmount(int $v)
 * @method string getDay()
 * @method void setDay(string $v)
 * @method ?string getItems()
 * @method void setItems(?string $v)
 * @method string getRequestId()
 * @method void setRequestId(string $v)
 * @method ?int getReversesId()
 * @method void setReversesId(?int $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method ?int getOfflineAt()
 * @method void setOfflineAt(?int $v)
 */
class KioskBooking extends BaseEntity {
	public const DEPOSIT = 'deposit';
	public const PAYOUT = 'payout';
	public const PURCHASE = 'purchase';

	protected int $eventId = 0;
	protected int $registrationId = 0;
	protected string $kind = '';
	/** In cents, positive if the child has more money afterwards. */
	protected int $amount = 0;
	protected string $day = '';
	/** What was bought: JSON [{product_id, name, price, quantity}], as it was called and priced then. */
	protected ?string $items = null;
	protected string $requestId = '';
	protected ?int $reversesId = null;
	protected string $createdBy = '';
	protected int $createdAt = 0;
	/** When it happened at the till, if that had no connection; createdAt is when it arrived here. */
	protected ?int $offlineAt = null;

	public function __construct() {
		foreach (['eventId', 'registrationId', 'amount', 'reversesId', 'createdAt', 'offlineAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** @return list<array{product_id: int, name: string, price: int, quantity: int}> */
	public function itemList(): array {
		return json_decode($this->items ?? '[]', true) ?: [];
	}
}
