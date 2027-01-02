<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method string getStartDate()
 * @method void setStartDate(string $v)
 * @method ?string getEndDate()
 * @method void setEndDate(?string $v)
 * @method ?string getLocation()
 * @method void setLocation(?string $v)
 * @method ?int getLocationId()
 * @method void setLocationId(?int $v)
 * @method ?string getFee()
 * @method void setFee(?string $v)
 * @method ?int getCapacity()
 * @method void setCapacity(?int $v)
 * @method ?int getAgeMin()
 * @method void setAgeMin(?int $v)
 * @method ?int getAgeMax()
 * @method void setAgeMax(?int $v)
 * @method ?string getRegDeadline()
 * @method void setRegDeadline(?string $v)
 * @method ?string getRegFields()
 * @method void setRegFields(?string $v)
 * @method ?int getRegStartAt()
 * @method void setRegStartAt(?int $v)
 * @method ?int getRegPausedAt()
 * @method void setRegPausedAt(?int $v)
 * @method ?int getRegOffAt()
 * @method void setRegOffAt(?int $v)
 * @method string getWebVisibility()
 * @method void setWebVisibility(string $v)
 * @method ?string getWebTags()
 * @method void setWebTags(?string $v)
 * @method string getWebTeam()
 * @method void setWebTeam(string $v)
 * @method string getConfirmation()
 * @method void setConfirmation(string $v)
 * @method ?string getTickets()
 * @method void setTickets(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getEventType()
 * @method void setEventType(string $v)
 * @method ?string getAudience()
 * @method void setAudience(?string $v)
 * @method bool getPresaleEnabled()
 * @method void setPresaleEnabled(bool $v)
 * @method ?string getPresaleUntil()
 * @method void setPresaleUntil(?string $v)
 * @method int getVerificationValidDays()
 * @method void setVerificationValidDays(int $v)
 * @method ?string getRemoteId()
 * @method void setRemoteId(?string $v)
 * @method ?int getLastPushedAt()
 * @method void setLastPushedAt(?int $v)
 * @method ?string getLastSyncStatus()
 * @method void setLastSyncStatus(?string $v)
 * @method bool getSyncPending()
 * @method void setSyncPending(bool $v)
 * @method ?string getMailConfirmation()
 * @method void setMailConfirmation(?string $v)
 * @method ?string getMailFields()
 * @method void setMailFields(?string $v)
 * @method ?int getBankAccountId()
 * @method void setBankAccountId(?int $v)
 * @method ?string getContactEmail()
 * @method void setContactEmail(?string $v)
 * @method int getKioskEnabled()
 * @method void setKioskEnabled(int $v)
 * @method ?int getKioskDailyLimit()
 * @method void setKioskDailyLimit(?int $v)
 * @method ?int getActionFolderId()
 * @method void setActionFolderId(?int $v)
 * @method ?int getPhotoFolderId()
 * @method void setPhotoFolderId(?int $v)
 * @method ?string getPhotoShareId()
 * @method void setPhotoShareId(?string $v)
 * @method ?string getPhotoViewShareId()
 * @method void setPhotoViewShareId(?string $v)
 * @method ?string getGapsIgnored()
 * @method void setGapsIgnored(?string $v)
 * @method ?int getArchivedAt()
 * @method void setArchivedAt(?int $v)
 * @method ?string getTermsUrl()
 * @method void setTermsUrl(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Event extends BaseEntity {
	public const CONFIRM_AUTO = 'auto';
	/** Every registration waits until the team confirms it. */
	public const CONFIRM_MANUAL = 'manual';

	/** On the website in every list. */
	public const WEB_LIST = 'list';
	/** Only in lists that ask for one of its tags, and for whoever has the link. */
	public const WEB_TAG = 'tag';
	public const WEB_OFF = 'off';

	/** Names on the website: of the people in charge, of the whole team, or none. */
	public const TEAM_LEADERS = 'leaders';
	public const TEAM_ALL = 'all';
	public const TEAM_NONE = 'none';

	/** Finished and without personal data; only the archive and Finances still know it. */
	public const STATUS_ARCHIVED = 'archived';

	protected string $title = '';
	protected ?string $description = null;
	protected string $startDate = '';
	protected ?string $endDate = null;
	/** What families read. */
	protected ?string $location = null;
	/** The saved location, see LocationService. */
	protected ?int $locationId = null;
	protected ?string $fee = null;
	protected ?int $capacity = null;
	protected ?int $ageMin = null;
	protected ?int $ageMax = null;
	protected ?string $regDeadline = null;
	protected ?string $regFields = null;
	protected ?int $regStartAt = null;
	protected ?int $regPausedAt = null;
	/** The website takes no registrations at all, since this moment. */
	protected ?int $regOffAt = null;
	protected string $webVisibility = self::WEB_LIST;
	/** Normalized by WebTags: "minis, zeltlager". */
	protected ?string $webTags = null;
	protected string $webTeam = self::TEAM_LEADERS;
	protected string $confirmation = self::CONFIRM_AUTO;
	protected ?string $tickets = null;
	protected string $status = 'draft';
	protected string $eventType = 'custom';
	protected ?string $audience = null;
	protected bool $presaleEnabled = false;
	protected ?string $presaleUntil = null;
	protected int $verificationValidDays = 30;
	protected ?string $remoteId = null;
	protected ?int $lastPushedAt = null;
	protected ?string $lastSyncStatus = null;
	protected bool $syncPending = false;
	/** Own confirmation email: JSON {subject, body}; null for the usual one of the website. */
	protected ?string $mailConfirmation = null;
	/** Values for the team's own placeholders in emails: JSON {name: value}. */
	protected ?string $mailFields = null;
	/** Account from leiterrunde_finanzen for the fee; null: the one in the plugin settings. */
	protected ?int $bankAccountId = null;
	/** Address for the families in the emails. */
	protected ?string $contactEmail = null;
	protected int $kioskEnabled = 0;
	/** Cents a child may spend per day; null: no limit. */
	protected ?int $kioskDailyLimit = null;
	/** Folders in Files. */
	protected ?int $actionFolderId = null;
	protected ?int $photoFolderId = null;
	/** Link that lets parents upload photos; null: they cannot. */
	protected ?string $photoShareId = null;
	/** Link that shows parents the photos the team chose; null: there is none. */
	protected ?string $photoViewShareId = null;
	/** Information the team does not need for this event, see EventGapsService: "flyer,age". */
	protected ?string $gapsIgnored = null;
	/** Own conditions of participation; null: those from the settings. */
	protected ?string $termsUrl = null;
	protected ?int $archivedAt = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function confirmsManually(): bool {
		return $this->confirmation === self::CONFIRM_MANUAL;
	}

	public function __construct() {
		foreach (['locationId', 'capacity', 'ageMin', 'ageMax', 'regStartAt', 'regPausedAt', 'regOffAt', 'lastPushedAt', 'bankAccountId', 'kioskEnabled', 'kioskDailyLimit', 'actionFolderId', 'photoFolderId', 'archivedAt', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
		$this->addType('syncPending', 'boolean');
		$this->addType('presaleEnabled', 'boolean');
		$this->addType('verificationValidDays', 'integer');
	}
}
