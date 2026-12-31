<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service\Sync;

use OCA\Leiterrunde\Module\IObligationProvider;
use OCA\Leiterrunde\Module\ISyncHandlerV2;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\ActivityGuardService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyProfileService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyService;
use OCA\LeiterrundeVeranstaltungen\Service\ManualRegistrationService;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\TicketService;

use OCA\Leiterrunde\Exception\ApiException;


class RegistrationSyncService implements ISyncHandlerV2 {
	private const CHANGES_LIMIT = 200;
	private const MAX_DATA_BYTES = 16384;
	/** Longest time the website may retry a registration it accepted while registration was open. */
	private const MAX_RETRY_SECONDS = 7 * 86400;

	public function __construct(
		private EventMapper $eventMapper,
		private RegistrationMapper $regMapper,
		private ModuleRegistry $modules,
		private FamilyService $families,
		private RegistrationApprovalService $approval,
		private MembershipService $memberships,
		private FlyerSyncService $flyers,
		private MemberListService $memberList,
		private FamilyProfileService $profiles,
		private EventSyncService $events,
		private ActivityGuardService $activity,
		private EventNotifyService $notify,
		private ConsentService $consents,
	) {
	}

	private static function boundedString(mixed $value, string $field, int $maxLength): string {
		if (!is_string($value) && !is_numeric($value)) {
			throw new ApiException('invalid ' . $field, 422);
		}
		$value = trim((string)$value);
		if (mb_strlen($value) > $maxLength) {
			throw new ApiException($field . ' too long', 422);
		}
		return $value;
	}

	private static function nullableBoundedString(mixed $value, string $field, int $maxLength): ?string {
		return $value === null ? null : self::boundedString($value, $field, $maxLength);
	}

	private static function encodeRegistrationData(mixed $value): ?string {
		if ($value === null) {
			return null;
		}
		if (!is_string($value) && !is_array($value)) {
			throw new ApiException('invalid registration.data', 422);
		}
		$encoded = is_string($value) ? $value : json_encode($value);
		if (!is_string($encoded) || strlen($encoded) > self::MAX_DATA_BYTES || !is_array(json_decode($encoded, true))) {
			throw new ApiException('invalid registration.data', 422);
		}
		return $encoded;
	}

	/**
	 * Handle inbound sync action. Returns local registration id.
	 * @throws ApiException
	 */
	public function handle(array $payload): int {
		$result = $this->handleV2($payload);
		return (int)($result['registration_id'] ?? 0);
	}

	/**
	 * @return array result data merged into the sync response body
	 * @throws ApiException
	 */
	public function handleV2(array $payload): array {
		$action = $payload['action'] ?? null;
		return match ($action) {
			'family_lookup' => $this->handleLookup($payload),
			'family_verify' => $this->handleFamilyVerify($payload),
			'guardian_verify' => $this->handleVerify($payload),
			'registration', 'payment', 'cancel' => $this->handleRegistrationActions($action, $payload),
			'registration_status' => $this->handleRegistrationStatus($payload),
			'registration_changes' => $this->handleRegistrationChanges($payload),
			'event_flyer' => $this->handleEventFlyer($payload),
			'member_check' => $this->handleMemberCheck($payload),
			'profile_code', 'profile_open', 'profile_show', 'profile_update' => $this->handleProfile($action, $payload),
			default => throw new ApiException('unknown action', 400),
		};
	}

	/** Family page of the website. */
	private function handleProfile(string $action, array $payload): array {
		$p = $payload['profile'] ?? null;
		if (!is_array($p)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$str = static fn (string $k): string => is_string($p[$k] ?? null) ? $p[$k] : '';
		if ($action === 'profile_show') {
			$res = $this->profiles->show($str('session_token'));
			$this->activity->enterWebRead((int)($res['families'][0]['id'] ?? 0), 'profile_show');
			return $res;
		}
		return match ($action) {
			'profile_code' => $this->profiles->requestCode($str('email')),
			'profile_open' => $this->profiles->open($str('email'), $str('challenge_token'), $str('code')),
			'profile_update' => $this->profiles->update($str('session_token'), is_array($p['change'] ?? null) ? $p['change'] : []),
		};
	}

	/** Live check for the form: only yes or no, never why or who. */
	private function handleMemberCheck(array $payload): array {
		$m = $payload['member'] ?? null;
		if (!is_array($m)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		return ['valid' => $this->memberList->check(
			self::boundedString($m['number'] ?? '', 'member.number', MembershipService::MAX_NUMBER_LEN),
			self::boundedString($m['first_name'] ?? '', 'member.first_name', 255),
			self::boundedString($m['last_name'] ?? '', 'member.last_name', 255),
			self::nullableBoundedString($m['birthdate'] ?? null, 'member.birthdate', 10),
		)];
	}

	private function handleLookup(array $payload): array {
		$lookup = $payload['lookup'] ?? null;
		if (!is_array($lookup)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		return $this->families->lookup(
			(string)($lookup['first_name'] ?? ''),
			(string)($lookup['last_name'] ?? ''),
			(string)($lookup['birthdate'] ?? ''),
		);
	}

	private function handleFamilyVerify(array $payload): array {
		$verify = $payload['verify'] ?? null;
		if (!is_array($verify)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$ids = $this->families->verifyLookupChallenge(
			(string)($verify['challenge_token'] ?? ''),
			(string)($verify['code'] ?? ''),
		);
		if ($ids === null) {
			throw new ApiException('invalid or expired verification code', 403);
		}
		$this->activity->enterWebRead((int)$ids['guardian_id'], 'family_verify');
		$now = time();
		$result = [
			'verified' => true,
			'lookup_token' => $this->families->issueLookupToken($ids['child_id'], $ids['guardian_id'], $now),
			'expires_at' => $now + FamilyService::LOOKUP_TOKEN_TTL,
			'emergency_contacts' => $this->families->emergencyContactHints($ids['guardian_id']),
		];
		$remoteEventId = self::boundedString($verify['event_id'] ?? '', 'event_id', 100);
		if ($remoteEventId !== '') {
			$event = $this->eventMapper->findByRemoteId($remoteEventId);
			if ($event === null) {
				throw new ApiException('unknown event', 404);
			}
			$access = $this->approval->validAccess($event, $ids['child_id']);
			$result['presale_access'] = $this->approval->hasAccess($event, $ids['child_id']);
			$result['presale_expires_at'] = $access?->getExpiresAt();
			$result['member'] = $this->approval->isVerifiedMember($ids['child_id']);
			$child = $this->families->peekChild(['lookup_token' => $result['lookup_token']], $now);
			$same = $this->families->sameFamily($ids['guardian_id'], null, $child, $now);
			$result['sibling_registered'] = $this->approval->hasSibling($event, $same['guardians'], null, $same['children']);
		}
		return $result;
	}

	private function handleVerify(array $payload): array {
		$verify = $payload['verify'] ?? null;
		if (!is_array($verify)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$token = trim((string)($verify['merge_token'] ?? ''));
		if ($token === '') {
			throw new ApiException('missing merge token', 400);
		}
		$ids = $this->families->verifyMergeToken($token);
		if ($ids === null) {
			throw new ApiException('invalid or expired merge token', 403);
		}
		return $this->families->mergeGuardians(
			$ids['child_id'],
			$ids['provisional_guardian_id'],
			$ids['existing_guardian_id'],
		);
	}

	private function handleRegistrationActions(string $action, array $payload): array {
		$reg = $payload['registration'] ?? null;
		if (!is_array($reg)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$remoteRegId = isset($reg['id']) ? self::boundedString($reg['id'], 'registration.id', 100) : '';
		if ($remoteRegId === '') {
			throw new ApiException('missing registration id', 400);
		}
		if (isset($reg['status']) && !in_array($reg['status'], ['active', 'cancelled'], true)) {
			throw new ApiException('invalid status', 400);
		}
		if (isset($reg['payment_state']) && !in_array($reg['payment_state'], ['open', 'paid', 'waived'], true)) {
			throw new ApiException('invalid payment_state', 400);
		}
		$event = isset($reg['event_id']) ? $this->eventMapper->findByRemoteId(self::boundedString($reg['event_id'], 'event_id', 100)) : null;
		if ($event === null) {
			throw new ApiException('unknown event', 404);
		}
		$existing = $this->regMapper->findByRemote($event->getId(), $remoteRegId);

		return match ($action) {
			'registration' => $this->upsertRegistration($event, $existing, $reg, $remoteRegId),
			'payment' => ['registration_id' => $this->handlePayment($event, $existing, $reg)],
			'cancel' => ['registration_id' => $this->handleCancel($event, $existing, $reg)],
			default => throw new ApiException('unknown action', 400),
		};
	}

	private function upsertRegistration($event, ?Registration $r, array $reg, ?string $remoteRegId): array {
		$family = ['child' => null, 'guardian' => null, 'email_match' => false, 'merge_token' => null];
		$isNew = $r === null;
		if ($isNew && (!isset($reg['name']) || self::boundedString($reg['name'], 'registration.name', 255) === '')) {
			throw new ApiException('missing registration name', 422);
		}
		if ($isNew) {
			// Familienzuordnung nur beim Anlegen — Re-Syncs dürfen keine
			// Duplikate erzeugen oder bestehende Verknüpfungen ändern.
			$plan = $this->planNew($event, $reg);
			$family = $this->families->resolveFamily($reg, $event->getEndDate() ?? $event->getStartDate(), time(), $plan['booking_guardian_id']);
			$r = new Registration();
			$r->setBookingId($plan['booking_id']);
			$this->approval->applyTicket($r, $plan['ticket']);
			$r->setEventId($event->getId());
			$r->setRemoteRegId($remoteRegId);
			$r->setCreatedAt(time());
		}
		if (isset($reg['name'])) $r->setName(self::boundedString($reg['name'], 'registration.name', 255));
		if (array_key_exists('email', $reg)) $r->setEmail(self::nullableBoundedString($reg['email'], 'registration.email', 320));
		if (array_key_exists('phone', $reg)) $r->setPhone(self::nullableBoundedString($reg['phone'], 'registration.phone', 100));
		if (array_key_exists('data', $reg)) $r->setData(self::encodeRegistrationData($reg['data']));
		$this->consents->receive($r, $reg, $event);
		if (isset($reg['payment_state'])) $r->setPaymentState((string)$reg['payment_state']);
		if (isset($reg['payment_ref'])) $r->setPaymentRef(self::boundedString($reg['payment_ref'], 'registration.payment_ref', 200));
		if (isset($reg['updated_at'])) $r->setRemoteUpdatedAt(self::parseTimestamp($reg['updated_at']));
		if ($isNew && $family['child'] !== null) {
			$r->setChildId($family['child']->getId());
			$r->setGuardianId($family['guardian']->getId());
		}
		// Mitgliedschaft vor dem Status klären: sie entscheidet über Vorverkauf und Mitgliederpreis.
		$membershipClaim = $isNew
			? $this->recordMembership($r->getChildId(), $plan)
			: $this->recordMembership($r->getChildId(), ['number' => '', 'group' => self::membershipGroup($reg), 'listed' => false]);
		$r = $this->approval->withPlaces($event, function () use ($r, $event, $reg, $isNew): Registration {
			$this->approval->applySyncStatus($r, $event, isset($reg['status']) ? (string)$reg['status'] : null, $isNew);
			$r->setUpdatedAt(time());
			return $r->getId() === null ? $this->regMapper->insert($r) : $this->regMapper->update($r);
		});

		if ($isNew) {
			$this->notify->registered($r);
		}
		if ($r->getStatus() === 'active') {
			$this->approval->ensureObligation($event, $r);
		}
		return [
			'registration_id' => $r->getId(),
			'membership_claim' => $membershipClaim,
			...$this->statusInfo($event, $r),
			...$this->ticketInfo($event, $r),
			'presale_access' => $this->approval->hasAccess($event, $r->getChildId()),
			'payment_ref' => $r->getPaymentRef(),
			'child_id' => $r->getChildId(),
			'guardian_id' => $r->getGuardianId(),
			'email_match' => $family['email_match'],
			'merge_token' => $family['merge_token'],
		];
	}

	/**
	 * The waiting list travels as "pending" with a flag: a website that does
	 * not know the flag still promises no place and asks for no payment.
	 */
	private function statusInfo(Event $event, Registration $r): array {
		$waitlisted = $r->getStatus() === RegistrationApprovalService::WAITLISTED;
		return [
			'status' => $waitlisted ? 'pending' : $r->getStatus(),
			'waitlisted' => $waitlisted,
			'places' => $this->approval->places($event),
		];
	}

	private function ticketInfo(Event $event, Registration $r): array {
		return [
			'ticket' => $r->getTicketId() ?? TicketService::REGULAR,
			'price' => round(RegistrationApprovalService::price($event, $r), 2),
			'awaiting_membership' => in_array($r->getStatus(), ['pending', RegistrationApprovalService::WAITLISTED], true) && $this->approval->awaitsMembership($r),
		];
	}

	/** Decisions of the team that the website explains to the family. The text is optional. */
	private static function reasonInfo(Registration $r): array {
		return [
			'cancel_reason' => $r->getStatus() === 'cancelled' ? $r->getCancelReason() : null,
			'declined' => $r->getStatus() === 'cancelled' && $r->getDeclined() === 1,
			'membership_rejection' => $r->getMemberRejectedAt() === null ? null
				: ['at' => $r->getMemberRejectedAt(), 'reason' => $r->getMemberRejectReason()],
		];
	}

	private static function membershipGroup(array $reg): string {
		$v = $reg['membership_group'] ?? '';
		return (is_string($v) || is_numeric($v)) && strlen((string)$v) <= 1024 ? trim((string)$v) : '';
	}

	/**
	 * Check everything about a new registration before anything is stored:
	 * opening time, ticket type and who may use it. The website already checks
	 * the same, but this decision is the one that counts.
	 * @return array{ticket: array{id: string, label: string, price: ?string}, booking_id: ?string, booking_guardian_id: ?int, number: string, group: string, listed: bool}
	 */
	private function planNew(Event $event, array $reg): array {
		$now = time();
		$accepted = self::parseTimestamp($reg['accepted_at'] ?? null) ?? $now;
		$accepted = max($now - self::MAX_RETRY_SECONDS, min($now, $accepted));
		if (!$this->approval->isOpen($event, $accepted)) {
			throw new ApiException('registration not open', 409);
		}
		$bookingId = self::boundedString($reg['booking_id'] ?? '', 'registration.booking_id', 64);
		$number = self::boundedString($reg['member_number'] ?? '', 'registration.member_number', MembershipService::MAX_NUMBER_LEN);
		$group = self::membershipGroup($reg);
		$ticket = TicketService::find($event, self::boundedString($reg['ticket'] ?? '', 'registration.ticket', 32));
		if ($ticket === null) {
			throw new ApiException('unknown ticket', 422);
		}

		$child = $this->families->peekChild($reg, $now);
		$childId = $child['child_id'] ?? null;
		$listed = $number !== '' && $group === ''
			&& $this->memberList->check($number, $child['first_name'] ?? '', $child['last_name'] ?? '', $child['birthdate'] ?? null);
		$member = $this->approval->isVerifiedMember($childId);
		if ($number !== '' && $group === '' && !$listed && !$member) {
			throw new ApiException('member number not confirmed', 422);
		}
		if ($ticket['id'] === TicketService::MEMBER && !$member && !$listed
			&& ($number === '' || !$this->memberships->isValidGroup($group))) {
			throw new ApiException('member number not confirmed', 422);
		}
		if (in_array($ticket['id'], [TicketService::REGULAR, TicketService::MEMBER, TicketService::SIBLING], true)) {
			$same = $this->families->sameFamily($child['guardian_id'] ?? null, $reg['guardian'] ?? null, $child, $now);
			$sibling = $this->approval->hasSibling($event, $same['guardians'], $bookingId === '' ? null : $bookingId, $same['children']);
			if ($ticket['id'] === TicketService::SIBLING && !$sibling) {
				throw new ApiException('sibling ticket not available', 422);
			}
			// The website cannot know about a sibling who was registered earlier. A cheaper ticket stays.
			$reduced = $sibling ? TicketService::find($event, TicketService::SIBLING) : null;
			if ($reduced !== null && (float)$reduced['price'] < (float)$ticket['price']) {
				$ticket = $reduced;
			}
		}

		$bookingGuardianId = null;
		foreach ($bookingId === '' ? [] : $this->regMapper->findForBooking($event->getId(), $bookingId) as $other) {
			$bookingGuardianId ??= $other->getGuardianId();
		}
		return [
			'ticket' => $ticket,
			'booking_id' => $bookingId === '' ? null : $bookingId,
			'booking_guardian_id' => $bookingGuardianId,
			'number' => $number,
			'group' => $group,
			'listed' => $listed,
		];
	}

	/**
	 * A number from the own list confirms the membership at once; members of
	 * partner associations are confirmed by the team.
	 */
	private function recordMembership(?int $childId, array $plan): ?string {
		if ($childId === null) {
			return null;
		}
		if ($plan['listed']) {
			$this->memberships->verifyByList($childId, $plan['number']);
			return 'verified';
		}
		return $plan['group'] === '' ? null : $this->memberships->claim($childId, $plan['group'], 'sync', null, $plan['number']);
	}

	private function handleRegistrationStatus(array $payload): array {
		$reg = $payload['registration'] ?? null;
		if (!is_array($reg)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$remoteRegId = isset($reg['id']) ? self::boundedString($reg['id'], 'registration.id', 100) : '';
		if ($remoteRegId === '') {
			throw new ApiException('missing registration id', 400);
		}
		$event = isset($reg['event_id']) ? $this->eventMapper->findByRemoteId(self::boundedString($reg['event_id'], 'event_id', 100)) : null;
		if ($event === null) {
			throw new ApiException('unknown event', 404);
		}
		$r = $this->regMapper->findByRemote($event->getId(), $remoteRegId);
		if ($r === null) {
			throw new ApiException('unknown registration', 404);
		}
		return [
			'registration_id' => $r->getId(),
			...$this->statusInfo($event, $r),
			...$this->ticketInfo($event, $r),
			...self::reasonInfo($r),
			'payment_state' => $r->getPaymentState(),
			'payment_ref' => $r->getPaymentRef(),
			'presale_access' => $this->approval->hasAccess($event, $r->getChildId()),
		];
	}

	/**
	 * Everything that changed since the last call. The website passes back
	 * `since` and `after_id` of the previous answer. Without personal data,
	 * except for registrations the team entered here: if the website asks for
	 * them with `manual`, it gets the name and address it needs for its emails.
	 */
	private function handleRegistrationChanges(array $payload): array {
		$c = $payload['changes'] ?? null;
		if (!is_array($c) || !is_int($c['since'] ?? null) || !is_int($c['after_id'] ?? null) || $c['since'] < 0 || $c['after_id'] < 0) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$now = time();
		$manual = ($c['manual'] ?? null) === true;
		if ($manual) {
			$this->events->noteFeature(ManualRegistrationService::FEATURE);
		}
		$rows = $this->regMapper->findChangedSince($c['since'], $c['after_id'], self::CHANGES_LIMIT);
		$events = [];
		$out = [];
		foreach ($rows as ['registration' => $r, 'event_remote_id' => $remoteId]) {
			$event = $events[$r->getEventId()] ??= $this->eventMapper->find($r->getEventId());
			$waitlisted = $r->getStatus() === RegistrationApprovalService::WAITLISTED;
			$out[] = [
				'id' => $r->getRemoteRegId(),
				'event_id' => $remoteId,
				'changed_at' => $r->getUpdatedAt(),
				'status' => $waitlisted ? 'pending' : $r->getStatus(),
				'waitlisted' => $waitlisted,
				...$this->ticketInfo($event, $r),
				...self::reasonInfo($r),
				'payment_state' => $r->getPaymentState(),
				'payment_ref' => $r->getPaymentRef(),
				...($manual ? self::manualInfo($r) : []),
			];
		}
		$more = count($rows) === self::CHANGES_LIMIT;
		$last = $more ? end($rows)['registration'] : null;
		return [
			'registrations' => $out,
			'more' => $more,
			// The last seconds are read again: a change may still be on its way into the database.
			'since' => $last?->getUpdatedAt() ?? max($c['since'], $now - 10),
			'after_id' => $last?->getId() ?? 0,
		];
	}

	private static function manualInfo(Registration $r): array {
		if (!str_starts_with((string)$r->getRemoteRegId(), ManualRegistrationService::ID_PREFIX) || (string)$r->getEmail() === '') {
			return [];
		}
		return ['manual' => ['name' => $r->getName(), 'email' => $r->getEmail(), 'booking_id' => (string)$r->getBookingId()]];
	}

	private function handleEventFlyer(array $payload): array {
		$flyer = $payload['flyer'] ?? null;
		if (!is_array($flyer)) {
			throw new ApiException('Invalid sync payload', 400);
		}
		$remoteEventId = self::boundedString($flyer['event_id'] ?? '', 'event_id', 100);
		$event = $remoteEventId === '' ? null : $this->eventMapper->findByRemoteId($remoteEventId);
		if ($event === null) {
			throw new ApiException('unknown event', 404);
		}
		$known = self::boundedString($flyer['known_sha256'] ?? '', 'known_sha256', 64);
		return [
			'flyer' => $this->flyers->approvedFlyer($event->getId(), $known),
			'features' => EventSyncService::FEATURES,
			'places' => $this->approval->places($event),
		];
	}

	private function handlePayment($event, ?Registration $r, array $reg): int {
		if ($r === null) {
			throw new ApiException('unknown registration', 404);
		}
		if (isset($reg['payment_state'])) {
			$r->setPaymentState((string)$reg['payment_state']);
		}
		if (isset($reg['updated_at'])) $r->setRemoteUpdatedAt(self::parseTimestamp($reg['updated_at']));
		$r->setUpdatedAt(time());
		$this->regMapper->update($r);
		return $r->getId();
	}

	public static function parseTimestamp(mixed $v): ?int {
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v)) {
			$v = trim($v);
			if (is_numeric($v)) {
				return (int)$v;
			}
			$t = strtotime($v);
			return $t === false ? null : $t;
		}
		return null;
	}

	private function handleCancel($event, ?Registration $r, array $reg): int {
		if ($r === null) {
			throw new ApiException('unknown registration', 404);
		}
		return $this->approval->cancel($r)->getId();
	}
}
