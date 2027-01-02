<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service\Sync;

use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\EventAccountService;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\TeamService;
use OCA\LeiterrundeVeranstaltungen\Service\TicketService;
use OCA\LeiterrundeVeranstaltungen\Service\WebTags;
use OCA\Leiterrunde\Service\Sync\Signer;
use OCA\Leiterrunde\Service\Sync\SourceAddress;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

class EventSyncService {
	/** Deletions WordPress has not confirmed yet: JSON {event id: unix time of the deletion}. */
	private const DELETIONS = 'pending_deletions';
	private const DELETION_MAX_AGE = 7 * 86400;
	/** What the website may use beyond the original contract; older plugins ignore it. */
	public const FEATURES = ['emergency_contacts', 'registration_changes', 'family_profile', 'sibling_price', 'consents'];

	public function __construct(
		private EventMapper $eventMapper,
		private IClientService $clientService,
		private SettingsService $settings,
		private ModuleConfigService $moduleConfig,
		private LoggerInterface $logger,
		private MembershipService $memberships,
		private MemberListService $memberList,
		private MailContext $mailContext,
		private RegistrationMapper $registrations,
		private ConsentService $consents,
		private WebsiteNoticeService $notices,
		private EventAccountService $account,
		private TeamService $team,
		private LocationService $locations,
	) {
	}

	/**
	 * Push event to the remote WordPress endpoint.
	 * @return array{ok: bool, error: ?string}
	 */
	public function push(Event $event): array {
		$remoteUrl = rtrim($this->moduleConfig->get('remote_url'), '/');
		if ($remoteUrl === '') {
			return $this->fail($event, 'Remote-URL ist nicht konfiguriert');
		}
		$secret = $this->settings->get('shared_secret');
		if ($secret === '') {
			return $this->fail($event, 'Shared-Secret ist nicht konfiguriert');
		}
		$payload = [
			'id' => $event->getId(),
			'features' => self::FEATURES,
			'title' => $event->getTitle(),
			'description' => $event->getDescription(),
			'start_date' => $event->getStartDate(),
			'end_date' => $event->getEndDate(),
			'location' => $event->getLocation(),
			// Address and point for the map, from plugin 3.23.0 on. The team's notes stay here.
			'place' => $this->locations->forWebsite($event),
			'fee' => $event->getFee() !== null ? round((float)$event->getFee(), 2) : null,
			'capacity' => $event->getCapacity(),
			'age' => ['min' => $event->getAgeMin(), 'max' => $event->getAgeMax()],
			'reg_deadline' => $event->getRegDeadline(),
			'reg_fields' => ConsentService::withPhotoField(json_decode((string)($event->getRegFields() ?? '[]'), true) ?: []),
			'consents' => $this->consents->forEvent($event),
			'event_type' => $event->getEventType(),
			'audience' => $event->getAudience(),
			'presale' => [
				'enabled' => $event->getPresaleEnabled(),
				'until' => $event->getPresaleUntil(),
				'verification_valid_days' => $event->getVerificationValidDays(),
			],
			'registration' => [
				'starts_at' => $event->getRegStartAt(),
				'enabled' => $event->getRegOffAt() === null,
				// Plugins before 3.13.0 do not know "enabled", for them it is a pause.
				'paused' => $event->getRegPausedAt() !== null || $event->getRegOffAt() !== null,
				// Without a bank account nobody is confirmed for now, so families read that the team looks at it.
				'confirmation' => $this->account->blocks($event) ? Event::CONFIRM_MANUAL : $event->getConfirmation(),
			],
			'tickets' => array_map(
				static fn (array $t) => ['id' => $t['id'], 'label' => $t['label'], 'price' => round((float)$t['price'], 2)],
				TicketService::configured($event)
			),
			// Whether a member number can be checked, and the partner associations whose members the team confirms.
			'membership' => [
				'own_list' => $this->memberList->hasMembers(),
				'groups' => $this->memberships->groups(),
			],
		];
		$payload['website'] = ['visibility' => $event->getWebVisibility(), 'tags' => WebTags::split($event->getWebTags())];
		if ($event->getWebVisibility() !== Event::WEB_LIST) {
			// Plugins before 3.13.0 do not know "website" and would show the event everywhere. This hides it there.
			$payload['status'] = 'draft';
		}
		$payload['team'] = $this->team->forWebsite($event, date('Y-m-d'));
		$confirmation = MailText::confirmation($event, $this->mailContext->values($event));
		if ($confirmation !== null) {
			$payload['confirmation_mail'] = $confirmation;
		}
		$account = $this->mailContext->account($event->getBankAccountId());
		if ($account !== null) {
			// The only account the website knows, from plugin 3.21.0 on.
			$payload['bank_account'] = array_intersect_key($account, ['holder' => 1, 'iban' => 1, 'bic' => 1, 'bank' => 1]);
		}
		$rawJson = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
		try {
			$client = new SyncClient($this->clientService, new Signer($secret));
			$res = $client->post($remoteUrl . '/wp-json/leiterrunde-anmeldung/v1/event', $rawJson);
			$data = json_decode($res['body'], true);
			if ($res['code'] >= 200 && $res['code'] < 300 && is_array($data)) {
				if (isset($data['remote_id'])) {
					if ($event->getRemoteId() === null) {
						// Entered by the team before the website knew the event: now it can write to these families.
						$this->registrations->touchLinked($event->getId(), time());
					}
					$event->setRemoteId((string)$data['remote_id']);
				}
				$features = is_array($data['features'] ?? null) ? array_values(array_filter($data['features'], 'is_string')) : [];
				$this->moduleConfig->set('website_features', (string)json_encode($features));
				$event->setStatus('published');
				$event->setLastPushedAt(time());
				$event->setLastSyncStatus('ok');
				$event->setSyncPending(false);
				$event->setUpdatedAt(time());
				$this->eventMapper->update($event);
				return ['ok' => true, 'error' => null];
			}
			return $this->fail($event, 'Sync-Fehler (HTTP ' . $res['code'] . ')');
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde Sync: ' . $e->getMessage());
			return $this->fail($event, 'Sync-Error: ' . $e->getMessage());
		}
	}

	/** What the plugin on the website can do, as of the last push; null before the first one. */
	public function websiteHas(string $feature): ?bool {
		$features = json_decode($this->moduleConfig->get('website_features', 'null'), true);
		return is_array($features) ? in_array($feature, $features, true) : null;
	}

	/** The website uses something that its last answer to a push did not mention yet, for example after an update. */
	public function noteFeature(string $feature): void {
		if ($this->websiteHas($feature) !== true) {
			$features = json_decode($this->moduleConfig->get('website_features', '[]'), true);
			$this->moduleConfig->set('website_features', (string)json_encode([...(is_array($features) ? $features : []), $feature]));
		}
	}

	/**
	 * Tell the website that an event was deleted, so it disappears there at once.
	 * Never throws: the deletion in Nextcloud must not depend on the website.
	 */
	public function announceDeletion(Event $event): void {
		if ($event->getStatus() !== 'published' && $event->getRemoteId() === null && !$event->getSyncPending()) {
			return; // never sent to the website
		}
		try {
			$pending = $this->pendingDeletions();
			$pending[$event->getId()] = time();
			$this->savePendingDeletions($pending);
			$this->sendDeletions();
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde Sync (deletion): ' . $e->getMessage());
		}
	}

	/**
	 * Tell the website that registrations, places or the flyer of an event changed,
	 * so it fetches the changes now and informs the families. Stays queued until
	 * the website confirms it. Never throws.
	 * @param ?string $deletedReg the website's id of a registration that is gone
	 */
	public function announceRegistrations(?int $eventId = null, ?string $deletedReg = null): void {
		$this->notices->announce($eventId, $deletedReg);
	}

	/**
	 * Send the conditions of participation and the privacy notice for their pages on
	 * the website, and the text for the end of all emails. Never throws;
	 * SyncRetryJob repeats it, for example until the plugin is new enough.
	 * @return string 'ok', 'old' (plugin before 3.18.0), 'old_privacy' (before 3.20.0), 'error' or 'off' (no website)
	 */
	public function pushTerms(): string {
		$remoteUrl = rtrim($this->moduleConfig->get('remote_url'), '/');
		$secret = $this->settings->get('shared_secret');
		if ($remoteUrl === '' || $secret === '') {
			return 'off';
		}
		$terms = $this->consents->termsPage();
		$privacy = $this->consents->privacyPage();
		$footer = $this->moduleConfig->get('mail_footer');
		try {
			$res = (new SyncClient($this->clientService, new Signer($secret)))->post(
				$remoteUrl . '/wp-json/leiterrunde-anmeldung/v1/event',
				(string)json_encode(['terms_page' => $terms, 'privacy_page' => $privacy, 'mail_footer' => $footer], JSON_UNESCAPED_SLASHES),
				10
			);
			$data = json_decode($res['body'], true);
			if ($res['code'] !== 200 || !is_array($data) || !is_string($data['terms_url'] ?? null)) {
				return $res['code'] === 422 ? 'old' : 'error';
			}
			$this->moduleConfig->set('consent_terms_page', self::pageUrl($data['terms_url']));
			$this->moduleConfig->set('consent_privacy_page', self::pageUrl($data['privacy_url'] ?? ''));
			// Plugins before 3.20.0 do not know the privacy notice and dropped it from the events, too.
			$hasPrivacy = is_string($data['privacy_url'] ?? null);
			if ($hasPrivacy && $this->moduleConfig->get('consent_privacy_old') !== '') {
				$this->eventMapper->markPublishedForSync();
				$this->moduleConfig->set('consent_privacy_old', '');
			} elseif (!$hasPrivacy && $privacy['text'] !== '') {
				$this->moduleConfig->set('consent_privacy_old', '1');
			}
			// Plugins before 3.19.0 do not know the text for the emails: keep trying until they do.
			$known = ($footer === '' || ($data['mail_footer'] ?? null) === true) && ($hasPrivacy || $privacy['text'] === '');
			if ($known && $this->consents->termsPage() === $terms && $this->consents->privacyPage() === $privacy && $this->moduleConfig->get('mail_footer') === $footer) {
				$this->moduleConfig->set('consent_terms_push', '');
			}
			return $hasPrivacy || $privacy['text'] === '' ? 'ok' : 'old_privacy';
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde Sync (terms): ' . $e->getMessage());
			return (int)$e->getCode() === 422 ? 'old' : 'error'; // the HTTP client throws on 4xx and 5xx
		}
	}

	private static function pageUrl(mixed $url): string {
		return is_string($url) && mb_strlen($url) <= 500 && preg_match('#^https?://[^\s<>"{}]+$#iD', $url) ? $url : '';
	}

	/** Send all open deletions; what fails stays queued for SyncRetryJob. */
	private function sendDeletions(): void {
		$pending = $this->pendingDeletions();
		$remoteUrl = rtrim($this->moduleConfig->get('remote_url'), '/');
		$secret = $this->settings->get('shared_secret');
		if ($pending === [] || $remoteUrl === '' || $secret === '') {
			return;
		}
		$client = new SyncClient($this->clientService, new Signer($secret));
		foreach ($pending as $id => $since) {
			$code = 0;
			try {
				$code = $client->post(
					$remoteUrl . '/wp-json/leiterrunde-anmeldung/v1/event',
					(string)json_encode(['id' => (int)$id, 'deleted' => true])
				)['code'];
			} catch (\Throwable $e) {
				$code = (int)$e->getCode(); // the HTTP client throws on 4xx and 5xx
				$this->logger->warning('Leiterrunde Sync (deletion): ' . $e->getMessage());
			}
			// 422: an older plugin that does not know deletions. It notices them by polling.
			if (($code >= 200 && $code < 300) || $code === 422 || $since < time() - self::DELETION_MAX_AGE) {
				unset($pending[$id]);
				$this->savePendingDeletions($pending);
			} elseif ($code === 0) {
				return; // website unreachable, do not wait for every single timeout
			}
		}
	}

	/** @return array<int, int> */
	private function pendingDeletions(): array {
		$pending = json_decode($this->moduleConfig->get(self::DELETIONS, '{}'), true);
		return is_array($pending) ? array_map('intval', $pending) : [];
	}

	/** @param array<int, int> $pending */
	private function savePendingDeletions(array $pending): void {
		$this->moduleConfig->set(self::DELETIONS, (string)json_encode((object)$pending));
	}

	private function fail(Event $event, string $message): array {
		$event->setLastSyncStatus('error: ' . $message);
		$event->setSyncPending(true);
		$event->setUpdatedAt(time());
		$this->eventMapper->update($event);
		return ['ok' => false, 'error' => $message];
	}

	/** Everything that still waits for the website, for the diagnostic page. Without personal data. */
	public function diagnostics(): array {
		$url = rtrim($this->moduleConfig->get('remote_url'), '/');
		$title = function (?int $id): ?string {
			try {
				return $id === null ? null : $this->eventMapper->findAnywhere($id)->getTitle();
			} catch (DoesNotExistException) {
				return null; // deleted in the meantime
			}
		};
		$notices = $this->notices->state();
		$notices['open'] = array_map(static fn (array $n) => $n + ['title' => $title($n['event_id'])], $notices['open']);
		$deletions = $this->pendingDeletions();
		return [
			'website' => $url,
			'encrypted' => str_starts_with($url, 'https://'),
			'secret' => $this->settings->get('shared_secret') !== '',
			'addresses' => $this->addresses(),
			'cron_at' => $this->moduleConfig->lastCron(),
			'notices' => $notices,
			'events' => array_map(static fn (Event $e) => [
				'id' => $e->getId(),
				'title' => $e->getTitle(),
				'failed' => str_starts_with((string)$e->getLastSyncStatus(), 'error'),
				'since' => $e->getUpdatedAt(),
			], $url === '' ? [] : $this->eventMapper->findSyncPending()),
			'deletions' => array_map(static fn (int $id, int $at) => ['event_id' => $id, 'since' => $at], array_keys($deletions), $deletions),
			'texts' => $url !== '' && $this->moduleConfig->get('consent_terms_push') !== '',
		];
	}

	/** @return ?array{allowed: string, seen: array} null with a core app before 0.0.18 */
	private function addresses(): ?array {
		if (!class_exists(SourceAddress::class)) {
			return null;
		}
		$seen = json_decode($this->settings->get('sync_source', '{}'), true);
		return ['allowed' => $this->settings->get('sync_allowed_ips'), 'seen' => is_array($seen) ? $seen : []];
	}

	/** Addresses the website may call from, on top of the signature; empty for no limit. */
	public function allowAddresses(string $list): void {
		$entries = class_exists(SourceAddress::class) ? SourceAddress::parse($list) : null;
		if ($entries === null || count($entries) > 50) {
			throw new ApiException('Please enter only IP addresses or networks, one per line', 422);
		}
		$this->settings->set('sync_allowed_ips', implode("\n", $entries));
	}

	/** Work through everything now instead of waiting for the background job. */
	public function sendNow(): void {
		$this->retryPending();
		$this->notices->test();
	}

	/** Retry open deletions, notices and all sync_pending events (called by SyncRetryJob). Without open changes, the website is not called. */
	public function retryPending(): int {
		$n = 0;
		try {
			$this->sendDeletions();
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde SyncRetry (deletion): ' . $e->getMessage());
		}
		try {
			$this->notices->run();
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde SyncRetry (notices): ' . $e->getMessage());
		}
		if ($this->moduleConfig->get('consent_terms_push') !== '') {
			$this->pushTerms();
		}
		foreach ($this->eventMapper->findSyncPending() as $event) {
			try {
				$this->push($event);
				$n++;
			} catch (\Throwable $e) {
				$this->logger->warning('Leiterrunde SyncRetry: ' . $e->getMessage());
			}
		}
		return $n;
	}
}
