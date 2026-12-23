<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method string getName()
 * @method void setName(string $v)
 * @method ?string getFamilyName()
 * @method void setFamilyName(?string $v)
 * @method ?string getEmail()
 * @method void setEmail(?string $v)
 * @method ?string getPhone()
 * @method void setPhone(?string $v)
 * @method ?string getMobile()
 * @method void setMobile(?string $v)
 * @method ?string getStreet()
 * @method void setStreet(?string $v)
 * @method ?string getHouseNumber()
 * @method void setHouseNumber(?string $v)
 * @method ?string getZip()
 * @method void setZip(?string $v)
 * @method ?string getCity()
 * @method void setCity(?string $v)
 * @method ?string getEmergencyName()
 * @method void setEmergencyName(?string $v)
 * @method ?string getEmergencyPhone()
 * @method void setEmergencyPhone(?string $v)
 * @method ?string getEmergencyExtra()
 * @method void setEmergencyExtra(?string $v)
 * @method bool getConsent()
 * @method void setConsent(bool $v)
 * @method int getLastUsedAt()
 * @method void setLastUsedAt(int $v)
 * @method ?int getPurgeAfter()
 * @method void setPurgeAfter(?int $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class Guardian extends BaseEntity {
	/** Name der sorgeberechtigten Person (Anrede in E-Mails), nicht der Familie. */
	protected string $name = '';
	protected ?string $familyName = null;
	protected ?string $email = null;
	protected ?string $phone = null;
	protected ?string $mobile = null;
	protected ?string $street = null;
	protected ?string $houseNumber = null;
	protected ?string $zip = null;
	protected ?string $city = null;
	protected ?string $emergencyName = null;
	protected ?string $emergencyPhone = null;
	/** Weitere Notfallkontakte als JSON-Liste; der erste steht in emergencyName/-Phone. */
	protected ?string $emergencyExtra = null;
	protected bool $consent = false;
	protected int $lastUsedAt = 0;
	protected ?int $purgeAfter = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['lastUsedAt', 'purgeAfter', 'createdAt', 'updatedAt'] as $p) {
			$this->addType($p, 'integer');
		}
		$this->addType('consent', 'boolean');
	}

	/** @return list<array{name: string, phone: string}> alle Notfallkontakte, der erste zuerst */
	public function emergencyContacts(): array {
		$out = [];
		$first = ['name' => (string)$this->emergencyName, 'phone' => (string)$this->emergencyPhone];
		if ($first !== ['name' => '', 'phone' => '']) {
			$out[] = $first;
		}
		$extra = json_decode($this->emergencyExtra ?? '[]', true);
		foreach (is_array($extra) ? $extra : [] as $c) {
			$out[] = ['name' => (string)($c['name'] ?? ''), 'phone' => (string)($c['phone'] ?? '')];
		}
		return $out;
	}

	/** @param list<array{name: string, phone: string}> $contacts */
	public function applyEmergencyContacts(array $contacts): void {
		$first = array_shift($contacts) ?? ['name' => '', 'phone' => ''];
		$this->setEmergencyName($first['name'] === '' ? null : $first['name']);
		$this->setEmergencyPhone($first['phone'] === '' ? null : $first['phone']);
		$this->setEmergencyExtra($contacts === [] ? null : json_encode($contacts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
	}

	public function jsonSerialize(): array {
		$out = parent::jsonSerialize();
		unset($out['emergency_extra']);
		$out['emergency_contacts'] = $this->emergencyContacts();
		return $out;
	}
}
