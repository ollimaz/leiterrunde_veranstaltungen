<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * One registration and one email. The unique pair makes sure that nobody gets an email twice.
 * Registrations with the same address share one message.
 *
 * @method int getMailId()
 * @method void setMailId(int $v)
 * @method int getRegistrationId()
 * @method void setRegistrationId(int $v)
 * @method ?string getAddressHash()
 * @method void setAddressHash(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?string getError()
 * @method void setError(?string $v)
 * @method int getAttempts()
 * @method void setAttempts(int $v)
 * @method int getNextAt()
 * @method void setNextAt(int $v)
 * @method int getChangedAt()
 * @method void setChangedAt(int $v)
 */
class EventMailRecipient extends BaseEntity {
	public const QUEUED = 'queued';
	public const SENDING = 'sending';
	public const SENT = 'sent';
	public const FAILED = 'failed';
	/** Deliberately not written to, also not later. */
	public const SKIPPED = 'skipped';
	/** The family already got this email for another child. */
	public const COVERED = 'covered';

	protected int $mailId = 0;
	protected int $registrationId = 0;
	protected ?string $addressHash = null;
	protected string $status = '';
	protected ?string $error = null;
	protected int $attempts = 0;
	protected int $nextAt = 0;
	protected int $changedAt = 0;

	public function __construct() {
		foreach (['mailId', 'registrationId', 'attempts', 'nextAt', 'changedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
