<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * One email to the families of an event. The text keeps its placeholders, they are filled in per family.
 *
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method string getRequestId()
 * @method void setRequestId(string $v)
 * @method string getSubject()
 * @method void setSubject(string $v)
 * @method string getBody()
 * @method void setBody(string $v)
 * @method string getAudience()
 * @method void setAudience(string $v)
 * @method ?string getRegistrationIds()
 * @method void setRegistrationIds(?string $v)
 * @method int getAutoLater()
 * @method void setAutoLater(int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method int getSendAt()
 * @method void setSendAt(int $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method ?string getReplyTo()
 * @method void setReplyTo(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class EventMail extends BaseEntity {
	/** Everyone whose registration is confirmed. */
	public const TO_CONFIRMED = 'confirmed';
	public const TO_SELECTED = 'selected';
	/** Nobody now, only registrations that are confirmed later. */
	public const TO_LATER = 'later';

	public const PLANNED = 'planned';
	/** The recipients are fixed; later registrations may still join. */
	public const STARTED = 'started';
	public const STOPPED = 'stopped';

	protected int $eventId = 0;
	protected string $requestId = '';
	protected string $subject = '';
	protected string $body = '';
	protected string $audience = '';
	protected ?string $registrationIds = null;
	protected int $autoLater = 0;
	protected string $status = '';
	protected int $sendAt = 0;
	protected string $createdBy = '';
	protected ?string $replyTo = null;
	protected int $createdAt = 0;

	public function __construct() {
		foreach (['eventId', 'autoLater', 'sendAt', 'createdAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}

	/** @return int[] */
	public function selectedIds(): array {
		$ids = json_decode((string)$this->registrationIds, true);
		return is_array($ids) ? array_map('intval', $ids) : [];
	}
}
