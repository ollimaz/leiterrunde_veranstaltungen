<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\ConsentTextMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\TermsNoticeService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Texts that families agree to when they register. */
class ConsentsController extends ApiController {
	/** Seconds spent on sending right away; the background job sends the rest. */
	private const SEND_NOW = 15;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private ConsentService $consents,
		private ConsentTextMapper $texts,
		private EventMapper $events,
		private EventSyncService $sync,
		private TermsNoticeService $notice,
		private EventMailService $mails,
		private ModuleConfigService $config,
		private AuditService $audit,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			return $this->all();
		});
	}

	private function all(): array {
		return $this->consents->settings() + [
			'terms_page' => $this->config->get('consent_terms_page'),
			'privacy_page' => $this->config->get('consent_privacy_page'),
			'notice' => $this->mayInform() ? $this->notice->state(TermsNoticeService::TERMS) : null,
			'privacy_notice' => $this->mayInform() ? $this->notice->state(TermsNoticeService::PRIVACY) : null,
		];
	}

	/** The email goes to families of all events, so it takes more than being in one team. */
	private function mayInform(): bool {
		return $this->perm->has('settings.manage') && $this->perm->has('messages.send');
	}

	#[NoAdminRequired]
	public function update(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('settings.manage');
			if ($this->consents->save($this->request->getParams())) {
				$this->events->markPublishedForSync();
			}
			// Also without a change: the page on the website may be new.
			return ['website' => $this->sync->pushTerms()] + $this->all();
		});
	}

	/** Tell the families that the conditions of participation or the privacy notice have changed. */
	#[NoAdminRequired]
	public function inform(string $summary = '', int $expected = 0, int $changed_at = 0, string $kind = TermsNoticeService::TERMS): JSONResponse {
		return $this->wrap(function () use ($summary, $expected, $changed_at, $kind) {
			self::checkKind($kind);
			$this->perm->require('settings.manage');
			$this->perm->require('messages.send');
			// Whoever clicks the link in the email has to find the new text.
			$website = $this->sync->pushTerms();
			if (!in_array($website, $kind === TermsNoticeService::TERMS ? ['ok', 'old_privacy'] : ['ok'], true) && $this->consents->settings()[$kind . '_url'] === '') {
				throw new ApiException('The website does not have the new text yet. Please try again later.', 503);
			}
			$user = $this->perm->requireLoggedIn();
			$sent = $this->notice->send($kind, $summary, $expected, $changed_at, $user->getUID(), $user->getEMailAddress());
			foreach ($sent['mails'] as $id) {
				$this->audit->diff('event_mail', $id, null, ['_action' => 'created', 'reason' => $kind]);
			}
			$until = time() + self::SEND_NOW;
			foreach ($sent['mails'] as $id) {
				if (time() < $until) {
					$this->mails->deliver($until - time(), $id);
				}
			}
			return ['sent_to' => $sent['families']] + $this->all();
		});
	}

	#[NoAdminRequired]
	public function dismiss(string $kind = TermsNoticeService::TERMS): JSONResponse {
		return $this->wrap(function () use ($kind) {
			self::checkKind($kind);
			$this->perm->require('settings.manage');
			$this->perm->require('messages.send');
			$this->notice->dismiss($kind);
			return $this->all();
		});
	}

	private static function checkKind(string $kind): void {
		if (!in_array($kind, [TermsNoticeService::TERMS, TermsNoticeService::PRIVACY], true)) {
			throw new ApiException('Invalid request', 422);
		}
	}

	/** The wording a family saw. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function text(string $version): JSONResponse {
		return $this->wrap(function () use ($version) {
			$this->perm->require('registrations.read');
			$text = $this->texts->findVersion($version) ?? throw new ApiException('Unknown wording', 404);
			return ['created_at' => $text->getCreatedAt(), 'content' => json_decode($text->getContent(), true)];
		});
	}
}
