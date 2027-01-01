<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Child;
use OCA\LeiterrundeVeranstaltungen\Db\ChildMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Guardian;
use OCA\LeiterrundeVeranstaltungen\Db\GuardianMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;

/**
 * Registrations that the team enters: children of a stored family, further
 * children of it, or a new family. Price, waiting list and membership follow
 * the same rules as on the website.
 *
 * The preview does exactly what registering does and then takes everything
 * back, so what the team sees is what it gets.
 */
class ManualRegistrationService {
	/** Registrations with this prefix come from Nextcloud; the website learns about them later. */
	public const ID_PREFIX = 'nc-';
	public const FEATURE = 'manual_registrations';
	public const AUTO = 'auto';
	private const MAX_CHILDREN = 10;
	private const MAX_DATA_BYTES = 16384;
	private const ID_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

	/* What the team has to confirm before anything is stored. */
	public const CONFIRM_CLOSED = 'closed';
	public const CONFIRM_FAMILY = 'family';
	public const CONFIRM_PRESALE = 'presale';

	public function __construct(
		private EventMapper $events,
		private RegistrationMapper $registrations,
		private GuardianMapper $guardians,
		private ChildMapper $children,
		private MembershipVerificationMapper $membershipRows,
		private FamilyService $families,
		private RegistrationApprovalService $approval,
		private EventAccountService $account,
		private MembershipService $memberships,
		private MemberListService $memberList,
		private ModuleConfigService $config,
		private EventSyncService $sync,
		private AuditService $audit,
	) {
	}

	/** @return array{own_list: bool, groups: string[]} which memberships can be entered */
	public function options(): array {
		return ['own_list' => $this->memberList->hasMembers(), 'groups' => $this->memberships->groups()];
	}

	/** What registering would do. Stores nothing. */
	public function preview(Event $event, array $in, bool $mayOverride, ?int $now = null): array {
		$rollback = new class('preview') extends \RuntimeException {
			public array $result = [];
		};
		try {
			$this->events->locked($event->getId(), function () use ($event, $in, $mayOverride, $now, $rollback): never {
				$rollback->result = $this->run($event, $in, $mayOverride, $now ?? time());
				throw $rollback;
			});
		} catch (\RuntimeException $e) {
			if ($e !== $rollback) {
				throw $e;
			}
		}
		// These rows are gone again.
		return ['children' => array_map(static fn (array $row) => ['id' => null] + $row, $rollback->result['children'])] + $rollback->result;
	}

	/** @param array $in like for preview(), plus request_id, confirmed, expected and by (the account) */
	public function register(Event $event, array $in, bool $mayOverride, ?int $now = null): array {
		$requestId = (string)($in['request_id'] ?? '');
		if (!preg_match('/^[0-9a-f]{32}$/D', $requestId)) {
			throw new ApiException('Invalid request', 422);
		}
		$result = $this->events->locked($event->getId(), function () use ($event, $in, $requestId, $mayOverride, $now): ?array {
			if ($this->registrations->findForBooking($event->getId(), $requestId) !== []) {
				return null; // double click or repeated request
			}
			$result = $this->run($event, $in, $mayOverride, $now ?? time());
			$confirmed = is_array($in['confirmed'] ?? null) ? $in['confirmed'] : [];
			$seen = array_map(static fn (array $row) => [$row['status'], $row['price']], $result['children']);
			// Somebody else may have taken the last place since the team looked at the preview.
			if (array_diff($result['confirm'], $confirmed) !== [] || !self::sameOutcome($seen, $in['expected'] ?? null)) {
				throw new ApiException('Something has changed in the meantime. Please check the registration again.', 409);
			}
			return $result;
		});
		if ($result === null) {
			return ['ok' => true, 'repeated' => true];
		}
		$this->sync->announceRegistrations();
		return ['ok' => true] + $result;
	}

	private static function sameOutcome(array $seen, mixed $expected): bool {
		if (!is_array($expected) || count($expected) !== count($seen)) {
			return false;
		}
		foreach ($seen as $i => [$status, $price]) {
			$e = $expected[$i] ?? null;
			if (!is_array($e) || ($e['status'] ?? null) !== $status || !is_numeric($e['price'] ?? null) || abs((float)$e['price'] - $price) > 0.004) {
				return false;
			}
		}
		return true;
	}

	/** Runs inside a transaction that also holds the places of the event. */
	private function run(Event $event, array $in, bool $mayOverride, int $now): array {
		$rows = $in['children'] ?? null;
		if (!is_array($rows) || $rows === [] || count($rows) > self::MAX_CHILDREN || array_filter($rows, 'is_array') !== $rows) {
			throw new ApiException('Please choose at least one child', 422);
		}
		$rows = array_values($rows);
		$closed = $this->closedReason($event, $now);
		$confirmPending = !empty($in['confirm_pending']);
		$overbook = !empty($in['overbook']);
		if (!$mayOverride && ($closed !== null || $confirmPending || $overbook)) {
			throw new ApiException($closed !== null
				? 'Registration is not open. Only people who may confirm registrations can register children now.'
				: 'You may not confirm registrations', 403);
		}
		$end = $event->getEndDate() ?? $event->getStartDate();

		$familyId = $in['family_id'] ?? null;
		$doubles = [];
		if ($familyId !== null) {
			$guardian = $this->guardians->find((int)$familyId);
		} else {
			$data = is_array($in['guardian'] ?? null) ? $in['guardian'] : [];
			FamilyService::checkContact($data);
			$doubles = $this->familiesWithEmail((string)($data['email'] ?? ''));
			$guardian = $this->families->newFamily($data, self::text($rows[0]['last_name'] ?? ''), !empty($in['consent']), $now);
		}

		$mail = $this->mailState($event, $guardian);
		$linked = in_array($mail, ['sent', 'unpublished'], true) && ($in['notify'] ?? true) !== false;
		$bookingId = (string)($in['request_id'] ?? '') ?: bin2hex(random_bytes(16));
		$out = [];
		foreach ($rows as $row) {
			$child = $this->child($guardian, $row, $end, $now);
			$doubles += isset($row['id']) ? [] : $this->familiesWithChild($child);
			$out[] = $this->registerChild($event, $guardian, $child, $row, $bookingId, $linked, $confirmPending, $overbook, (string)($in['by'] ?? ''), $now);
		}
		return [
			'children' => $out,
			'guardian_id' => $familyId === null ? null : $guardian->getId(),
			'closed' => $closed,
			'mail' => $mail,
			'email' => $guardian->getEmail(),
			'emergency_contact' => $guardian->emergencyContacts() !== [],
			'possible_families' => array_values(array_diff_key($doubles, [$guardian->getId() => 1])),
			'confirm' => array_values(array_filter([
				$closed !== null ? self::CONFIRM_CLOSED : null,
				array_diff_key($doubles, [$guardian->getId() => 1]) !== [] ? self::CONFIRM_FAMILY : null,
				array_filter($out, static fn (array $row) => $row['presale_held'] && $row['status'] === 'active') !== [] ? self::CONFIRM_PRESALE : null,
			])),
			'may_override' => $mayOverride,
		];
	}

	private function registerChild(Event $event, Guardian $guardian, Child $child, array $row, string $bookingId, bool $linked,
		bool $confirmPending, bool $overbook, string $by, int $now): array {
		$name = trim($child->getFirstName() . ' ' . $child->getLastName());
		$this->refuseSecond($event, $child, $name);
		$this->membership($child, $row, $name);
		$ticket = $this->ticket($event, $guardian, $child, self::text($row['ticket'] ?? self::AUTO), $bookingId, $name, $now);
		[$data, $missing] = self::answers($event, $row['data'] ?? null, $name);

		$id = self::newId();
		$r = new Registration();
		$r->setEventId($event->getId());
		// Without an ID the website never hears of it and writes no emails.
		$r->setRemoteRegId($linked ? $id : null);
		$r->setPaymentRef('EVT' . $event->getId() . '-REG' . $id);
		$r->setBookingId($bookingId);
		$r->setChildId($child->getId());
		$r->setGuardianId($guardian->getId());
		$r->setName(mb_substr($name, 0, 255));
		$r->setEmail($guardian->getEmail());
		$r->setPhone($guardian->getMobile() ?? $guardian->getPhone());
		$r->setData((string)json_encode((object)$data, JSON_UNESCAPED_UNICODE));
		$photos = self::text($row['photo_consent'] ?? '');
		if ($photos !== '') {
			ConsentService::change($r, $photos, $by, $now);
		}
		$r->setCreatedAt($now);
		$r->setUpdatedAt($now);
		$this->approval->applyTicket($r, $ticket);
		$this->approval->applySyncStatus($r, $event, null, true, $now);

		// Whoever still waits for the membership decision cannot be confirmed: the price depends on it.
		$awaiting = $this->approval->awaitsMembership($r);
		$rule = $r->getStatus();
		$blocked = $this->account->blocks($event);
		if (!$awaiting && !$blocked && (($rule === 'pending' && $confirmPending) || ($rule === RegistrationApprovalService::WAITLISTED && $overbook))) {
			$r->setStatus('active');
		}
		$r = $this->registrations->insert($r);
		if ($r->getStatus() === 'active') {
			$this->approval->ensureObligation($event, $r);
		}
		$this->audit->diff('registration', $r->getId(), null, ['_action' => 'registered_by_team']);

		$age = AgeRange::ageOn($child->getBirthdate(), $event->getStartDate());
		return [
			'id' => $r->getId(),
			'name' => $r->getName(),
			'status' => $r->getStatus(),
			'rule_status' => $rule,
			'awaiting_membership' => $awaiting,
			'awaiting_account' => $blocked,
			'presale_held' => $this->approval->heldByPresale($event, $child->getId(), $now),
			'ticket_id' => $r->getTicketId(),
			'ticket_label' => $r->getTicketLabel(),
			'price' => round(RegistrationApprovalService::price($event, $r), 2),
			'age' => $age,
			'age_warning' => AgeRange::check($event, $age),
			'missing' => $missing,
		];
	}

	/** Why the website would not take a registration right now, null if it would. */
	private function closedReason(Event $event, int $now): ?string {
		$today = date('Y-m-d', $now);
		$off = $event->getRegOffAt() !== null || $event->getWebVisibility() === Event::WEB_OFF;
		if (max($event->getStartDate(), (string)$event->getEndDate()) < $today) {
			return 'over';
		}
		if ($off) {
			return 'off';
		}
		if (($event->getRegDeadline() ?: $event->getStartDate()) < $today) {
			return 'deadline';
		}
		if ($event->getRegStartAt() !== null && $now < $event->getRegStartAt()) {
			return 'not_started';
		}
		return $this->approval->isOpen($event, $now) ? null : 'paused';
	}

	/** Whether the website can write to the family. */
	private function mailState(Event $event, Guardian $guardian): string {
		return match (true) {
			(string)$guardian->getEmail() === '' => 'no_email',
			$this->config->get('remote_url') === '' => 'no_website',
			$this->sync->websiteHas(self::FEATURE) === false => 'old_website',
			$event->getRemoteId() === null => 'unpublished',
			default => 'sent',
		};
	}

	/** Chosen child of the family, or a new one. A child the family already has is not stored twice. */
	private function child(Guardian $guardian, array $row, ?string $eventEnd, int $now): Child {
		if (isset($row['id'])) {
			$child = $this->children->find((int)$row['id']);
			if ($child->getGuardianId() !== $guardian->getId()) {
				throw new ApiException('The child belongs to another family', 422);
			}
		} else {
			$child = $this->families->addChild($guardian, $row, $eventEnd, $now);
		}
		$this->families->keepForEvent($guardian, $child, $eventEnd, $now);
		return $child;
	}

	/** @return array<int, array> family → short description */
	private function familiesWithEmail(string $email): array {
		$out = [];
		foreach (trim($email) === '' ? [] : $this->guardians->findAllByEmail($email) as $g) {
			$out[$g->getId()] = $this->familyRow($g);
		}
		return $out;
	}

	/** @return array<int, array> families that have a child with this name and birthdate */
	private function familiesWithChild(Child $child): array {
		$out = [];
		$ids = array_map(static fn (Child $c) => $c->getGuardianId(), $this->children->findByLookup($child->getNameNorm(), $child->getBirthdate()));
		foreach ($this->guardians->findByIds(array_values(array_unique(array_diff($ids, [$child->getGuardianId()])))) as $g) {
			$out[$g->getId()] = $this->familyRow($g);
		}
		return $out;
	}

	private function familyRow(Guardian $g): array {
		$children = $this->children->findForGuardian($g->getId());
		return [
			'id' => $g->getId(),
			'family_name' => $g->getFamilyName() ?: ($children === [] ? $g->getName() : FamilyService::defaultFamilyName($children[0]->getLastName())),
			'name' => $g->getName(),
			'email' => $g->getEmail(),
			'city' => $g->getCity(),
			'children' => array_map(static fn (Child $c) => trim($c->getFirstName() . ' ' . $c->getLastName()), $children),
		];
	}

	/** The same person, also when stored in another family. */
	private function refuseSecond(Event $event, Child $child, string $name): void {
		foreach ($this->children->findByLookup($child->getNameNorm(), $child->getBirthdate()) as $same) {
			foreach ($this->registrations->findForChild($same->getId()) as $r) {
				if ($r->getEventId() === $event->getId() && $r->getStatus() !== 'cancelled') {
					throw new ApiException('%s is already registered for this event', 409, [$name]);
				}
			}
		}
	}

	private function membership(Child $child, array $row, string $name): void {
		$number = self::text($row['member_number'] ?? '', MembershipService::MAX_NUMBER_LEN);
		$group = self::text($row['membership_group'] ?? '', MembershipService::MAX_GROUP_LEN);
		if ($this->memberships->isVerified($child->getId())) {
			return;
		}
		if ($group !== '') {
			if ($this->memberships->claim($child->getId(), $group, 'team', null, $number) === 'invalid_group') {
				throw new ApiException('Unknown association', 422);
			}
		} elseif ($number !== '') {
			if (!$this->memberList->check($number, $child->getFirstName(), $child->getLastName(), $child->getBirthdate())) {
				throw new ApiException('The member number of %s is not on the member list, or the name does not match', 422, [$name]);
			}
			$this->memberships->verifyByList($child->getId(), $number);
		}
	}

	/** @return array{id: string, label: string, price: ?string} the cheapest ticket the child is entitled to, or the chosen one */
	private function ticket(Event $event, Guardian $guardian, Child $child, string $wanted, string $bookingId, string $name, int $now): array {
		$status = $this->membershipRows->findForChild($child->getId())?->getStatus();
		$member = in_array($status, [MembershipVerification::STATUS_VERIFIED, MembershipVerification::STATUS_PENDING], true);
		if ($wanted !== self::AUTO) {
			$ticket = $wanted === '' ? null : TicketService::find($event, $wanted);
			if ($ticket === null) {
				throw new ApiException('Unknown ticket type', 422);
			}
			if ($wanted === TicketService::MEMBER && !$member) {
				throw new ApiException('For the member price, please enter the membership of %s', 422, [$name]);
			}
			return $ticket;
		}
		$same = $this->families->sameFamily($guardian->getId(), null,
			['child_id' => $child->getId(), 'first_name' => $child->getFirstName(), 'last_name' => $child->getLastName(), 'birthdate' => $child->getBirthdate()], $now);
		$may = [
			TicketService::SIBLING => $this->approval->hasSibling($event, $same['guardians'], $bookingId, $same['children']),
			TicketService::MEMBER => $member,
		];
		$best = TicketService::find($event, TicketService::REGULAR);
		foreach (array_keys(array_filter($may)) as $id) {
			$ticket = TicketService::find($event, $id);
			if ($ticket !== null && (float)$ticket['price'] < (float)$best['price']) {
				$best = $ticket;
			}
		}
		return $best;
	}

	/**
	 * Answers to the event's questions, stored like those from the website.
	 * @return array{0: array<string, string>, 1: list<string>} answers and the labels of required questions without one
	 */
	private static function answers(Event $event, mixed $raw, string $name): array {
		$raw = is_array($raw) ? $raw : [];
		$fields = json_decode((string)$event->getRegFields(), true);
		$data = [];
		$missing = [];
		foreach (is_array($fields) ? $fields : [] as $f) {
			$key = is_array($f) ? (string)($f['key'] ?? '') : '';
			if ($key === '') {
				continue;
			}
			$type = $f['type'] ?? 'text';
			$label = (string)($f['label'] ?? $key);
			$v = $raw[$key] ?? '';
			if ($type === 'checkbox') {
				$v = in_array($v, [true, 1, '1'], true) ? '1' : '';
			} else {
				$v = self::text($v, 4000);
				$valid = $v === '' || match ($type) {
					'select' => in_array($v, array_map('strval', is_array($f['options'] ?? null) ? $f['options'] : []), true),
					'number' => is_numeric($v = str_replace(',', '.', $v)),
					'date' => FamilyService::isValidDate($v),
					'email' => filter_var($v, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false,
					default => true,
				};
				if (!$valid) {
					throw new ApiException('Please check the answer to "%1$s" for %2$s', 422, [$label, $name]);
				}
			}
			if ($v !== '') {
				$data[$key] = $v;
			} elseif (!empty($f['required'])) {
				$missing[] = $label;
			}
		}
		if (strlen((string)json_encode($data)) > self::MAX_DATA_BYTES) {
			throw new ApiException('The answers are too long', 422);
		}
		return [$data, $missing];
	}

	private static function text(mixed $v, int $max = 255): string {
		$v = is_scalar($v) ? trim((string)$v) : '';
		if (mb_strlen($v) > $max) {
			throw new ApiException('One of the entries is too long', 422);
		}
		return $v;
	}

	/** Short, because it is part of the payment reference that families type. */
	private static function newId(): string {
		$id = self::ID_PREFIX;
		for ($i = 0; $i < 12; $i++) {
			$id .= self::ID_ALPHABET[random_int(0, strlen(self::ID_ALPHABET) - 1)];
		}
		return $id;
	}
}
