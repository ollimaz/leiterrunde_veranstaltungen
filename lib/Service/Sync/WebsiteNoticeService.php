<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service\Sync;

use OCA\Leiterrunde\Service\SettingsService;
use OCA\Leiterrunde\Service\Sync\Signer;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\WebNotice;
use OCA\LeiterrundeVeranstaltungen\Db\WebNoticeMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Tells the website that registrations, places or a flyer changed, so that it
 * fetches them now instead of asking all the time.
 *
 * Every change stays in a queue until the website confirms that it got it. A
 * notice has no personal data, only ids. Without changes the website hears from
 * us once a day, which is how it knows that notices arrive; if they stop, it asks
 * regularly again (plugin 3.21.0, class Notices).
 */
class WebsiteNoticeService {
	private const BATCH = 200;
	private const MAX_AGE = 7 * 86400;
	private const SIGN_OF_LIFE = 20 * 3600;
	/** When the website last confirmed a notice. */
	private const CONFIRMED = 'website_notice_at';

	public function __construct(
		private WebNoticeMapper $queue,
		private RegistrationMapper $registrations,
		private IClientService $clientService,
		private SettingsService $settings,
		private ModuleConfigService $config,
		private LoggerInterface $logger,
	) {
	}

	/** Queue a change and try to deliver it right away. Never throws. */
	public function announce(?int $eventId, ?string $deletedReg = null, ?int $now = null): void {
		$now ??= time();
		if ($this->target() === null) {
			return; // no website
		}
		try {
			$n = new WebNotice();
			$n->setEventId($eventId);
			$n->setDeletedReg($deletedReg);
			$n->setCreatedAt($now);
			$this->queue->insert($n);
			$this->deliver($now);
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde website notice: ' . $e->getMessage());
		}
	}

	/**
	 * Regular run. Looks only into our own database and calls the website if
	 * something is open, if a registration changed on a way that nobody announced,
	 * or if it is time for a sign of life.
	 */
	public function run(?int $now = null): void {
		$now ??= time();
		if ($this->target() === null) {
			return;
		}
		$last = (int)$this->config->get(self::CONFIRMED, '0');
		if ($this->queue->findOpen(1) !== [] || $last < $now - self::SIGN_OF_LIFE || $this->registrations->findChangedSince($last, 0, 1) !== []) {
			$this->deliver($now);
		}
	}

	/** @return ?array{string, string} address and secret */
	private function target(): ?array {
		$url = rtrim($this->config->get('remote_url'), '/');
		$secret = $this->settings->get('shared_secret');
		return $url === '' || $secret === '' ? null : [$url . '/wp-json/leiterrunde-anmeldung/v1/event', $secret];
	}

	private function deliver(int $now): void {
		[$url, $secret] = $this->target();
		do {
			$open = $this->queue->findOpen(self::BATCH);
			$ids = array_map(static fn (WebNotice $n) => $n->getId(), $open);
			$values = static fn (callable $get) => array_values(array_unique(array_filter(array_map($get, $open), static fn ($v) => $v !== null)));
			try {
				$res = (new SyncClient($this->clientService, new Signer($secret)))->post($url, (string)json_encode([
					'registrations_changed' => true,
					'ack' => true,
					'events' => $values(static fn (WebNotice $n) => $n->getEventId()),
					'deleted_registrations' => $values(static fn (WebNotice $n) => $n->getDeletedReg()),
				], JSON_UNESCAPED_SLASHES), 5);
				$data = json_decode($res['body'], true);
				// Something in between may answer with a page of its own, so only the answer of the plugin counts.
				$confirmed = $res['code'] === 200 && is_array($data) && ($data['ok'] ?? null) === true;
			} catch (\Throwable $e) {
				$this->logger->info('Leiterrunde website notice: ' . $e->getMessage());
				$confirmed = false;
			}
			if (!$confirmed) {
				// After a week, the website has found it by asking.
				$this->queue->deleteIds(array_map(static fn (WebNotice $n) => $n->getId(), array_filter($open, static fn (WebNotice $n) => $n->getCreatedAt() < $now - self::MAX_AGE)));
				return;
			}
			$this->queue->deleteIds($ids);
			$this->config->set(self::CONFIRMED, (string)$now);
		} while (count($open) === self::BATCH);
	}
}
