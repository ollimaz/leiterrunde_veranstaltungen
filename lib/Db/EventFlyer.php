<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method int getEventId()
 * @method void setEventId(int $v)
 * @method int getFileId()
 * @method void setFileId(int $v)
 * @method string getFileOwner()
 * @method void setFileOwner(string $v)
 * @method string getFileName()
 * @method void setFileName(string $v)
 * @method string getOrigName()
 * @method void setOrigName(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getUploadedBy()
 * @method void setUploadedBy(string $v)
 * @method int getUploadedAt()
 * @method void setUploadedAt(int $v)
 * @method ?string getReviewedBy()
 * @method void setReviewedBy(?string $v)
 * @method ?int getReviewedAt()
 * @method void setReviewedAt(?int $v)
 * @method ?string getReviewNote()
 * @method void setReviewNote(?string $v)
 * @method ?string getApprovedSha256()
 * @method void setApprovedSha256(?string $v)
 */
class EventFlyer extends BaseEntity {
	public const STATUS_PENDING = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';

	protected int $eventId = 0;
	protected int $fileId = 0;
	protected string $fileOwner = '';
	protected string $fileName = '';
	protected string $origName = '';
	protected string $status = self::STATUS_PENDING;
	protected string $uploadedBy = '';
	protected int $uploadedAt = 0;
	protected ?string $reviewedBy = null;
	protected ?int $reviewedAt = null;
	protected ?string $reviewNote = null;
	/** SHA-256 of the content that was approved; a file changed later no longer matches. */
	protected ?string $approvedSha256 = null;

	public function __construct() {
		foreach (['eventId', 'fileId', 'uploadedAt', 'reviewedAt'] as $p) {
			$this->addType($p, 'integer');
		}
	}
}
