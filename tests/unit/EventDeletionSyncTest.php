<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\Leiterrunde\Service\Sync\Signer;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCA\LeiterrundeVeranstaltungen\Service\MembershipService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\WebTags;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventDeletionSyncTest extends TestCase {
	private string $privacy = '';
	private int $marked = 0;
	/** @var array<string, string> */
	private array $config = ['remote_url' => 'https://web.example/'];
	/** @var array<int, array{url: string, options: array}> */
	private array $sent = [];
	/** HTTP status of the website; 0 = unreachable. The Nextcloud client throws from 400 on. */
	private int $code = 200;
	private string $body = '{"ok":true}';

	private function service(): EventSyncService {
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $key, string $default = ''): string => $this->config[$key] ?? $default);
		$config->method('set')->willReturnCallback(function (string $key, string $value): void {
			$this->config[$key] = $value;
		});
		$settings = $this->createStub(SettingsService::class);
		$settings->method('get')->willReturn('geheim');
		$client = $this->createStub(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $options): IResponse {
			$this->sent[] = ['url' => $url, 'options' => $options];
			if ($this->code === 0 || $this->code >= 400) {
				throw new \RuntimeException('http', $this->code);
			}
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn($this->code);
			$response->method('getBody')->willReturnCallback(fn () => $this->body);
			return $response;
		});
		$clients = $this->createStub(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$events = $this->createStub(EventMapper::class);
		$events->method('findSyncPending')->willReturn([]);
		$events->method('markPublishedForSync')->willReturnCallback(function (): void {
			$this->marked++;
		});
		$consents = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\ConsentService::class);
		$consents->method('privacyPage')->willReturn(['text' => $this->privacy, 'changed_at' => 1]);
		return new EventSyncService($events, $clients, $settings, $config, $this->createStub(LoggerInterface::class), $this->createStub(MembershipService::class), $this->createStub(MemberListService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\MailContext::class),
			$this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper::class), $consents, $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\Sync\WebsiteNoticeService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\EventAccountService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\TeamService::class), $this->createStub(\OCA\LeiterrundeVeranstaltungen\Service\LocationService::class));
	}

	private function event(int $id, string $status = 'published', ?string $remoteId = 'evt-1'): Event {
		$event = new Event();
		$event->setId($id);
		$event->setStatus($status);
		$event->setRemoteId($remoteId);
		return $event;
	}

	private function queued(): array {
		return array_keys(json_decode($this->config['pending_deletions'] ?? '{}', true));
	}

	public function testOwnEmailFooterIsSentUntilThePluginKnowsIt(): void {
		$this->config += ['mail_footer' => 'Eigener Hinweis', 'consent_terms_push' => '1'];
		$this->body = '{"ok":true,"terms_url":""}';
		$this->assertSame('ok', $this->service()->pushTerms());
		$this->assertSame('1', $this->config['consent_terms_push'], 'an older plugin ignores the footer');
		$this->body = '{"ok":true,"terms_url":"","mail_footer":true}';
		$this->service()->retryPending();
		$this->assertSame('', $this->config['consent_terms_push']);
		$this->assertSame('Eigener Hinweis', json_decode($this->sent[1]['options']['body'], true)['mail_footer']);
	}

	public function testEventsGoOutAgainOnceThePluginKnowsThePrivacyNotice(): void {
		$this->config += ['consent_terms_push' => '1'];
		$this->privacy = 'Text';
		$this->body = '{"ok":true,"terms_url":"","mail_footer":true}';
		$this->assertSame('old_privacy', $this->service()->pushTerms());
		$this->assertSame(['1', 0], [$this->config['consent_terms_push'], $this->marked]);
		$this->body = '{"ok":true,"terms_url":"","mail_footer":true,"privacy_url":"https://web.example/datenschutz/"}';
		$this->assertSame('ok', $this->service()->pushTerms());
		$this->assertSame(['', 1, 'https://web.example/datenschutz/'], [$this->config['consent_terms_push'], $this->marked, $this->config['consent_privacy_page']]);
		$this->service()->pushTerms();
		$this->assertSame(1, $this->marked, 'only once');
	}

	public function testDeletionIsSignedAndSentAtOnce(): void {
		$this->service()->announceDeletion($this->event(12));
		$this->assertCount(1, $this->sent);
		$this->assertSame('https://web.example/wp-json/leiterrunde-anmeldung/v1/event', $this->sent[0]['url']);
		$o = $this->sent[0]['options'];
		$this->assertSame('{"id":12,"deleted":true}', $o['body']);
		$this->assertSame((new Signer('geheim'))->sign($o['body'], (int)$o['headers']['X-LR-Timestamp']), $o['headers']['X-LR-Signature']);
		$this->assertSame([], $this->queued());
	}

	public function testEventThatWasNeverSentIsNotAnnounced(): void {
		$this->service()->announceDeletion($this->event(12, 'draft', null));
		$this->assertSame([], $this->sent);
	}

	public function testDraftThatWasOnlineIsAnnounced(): void {
		$this->service()->announceDeletion($this->event(12, 'draft'));
		$this->assertCount(1, $this->sent);
	}

	public function testUnreachableWebsiteDoesNotBreakTheDeletionAndIsRetried(): void {
		$service = $this->service();
		$this->code = 0;
		$service->announceDeletion($this->event(12));
		$service->announceDeletion($this->event(13));
		$this->assertCount(2, $this->sent, 'one attempt per deletion');
		$this->assertSame([12, 13], $this->queued());
		$this->code = 503;
		$service->retryPending();
		$this->assertSame([12, 13], $this->queued());
		$this->code = 200;
		$service->retryPending();
		$this->assertSame([], $this->queued());
		$n = count($this->sent);
		$service->retryPending();
		$this->assertCount($n, $this->sent);
	}

	public function testOlderPluginIsNotAskedAgain(): void {
		$this->code = 422;
		$this->service()->announceDeletion($this->event(12));
		$this->assertSame([], $this->queued());
	}

	public function testGivesUpAfterAWeek(): void {
		$this->config['pending_deletions'] = json_encode([12 => time() - 8 * 86400]);
		$this->code = 503;
		$this->service()->retryPending();
		$this->assertCount(1, $this->sent);
		$this->assertSame([], $this->queued());
	}

	/** What the website learns about an event. */
	private function pushed(Event $event): array {
		$event->setTitle('Lager');
		$event->setStartDate('2027-07-24');
		$this->assertTrue($this->service()->push($event)['ok']);
		return json_decode(end($this->sent)['options']['body'], true);
	}

	public function testPushSaysWhereTheEventIsShown(): void {
		$p = $this->pushed($this->event(12));
		$this->assertSame(['visibility' => 'list', 'tags' => []], $p['website']);
		$this->assertArrayNotHasKey('status', $p);
		$this->assertSame([true, false], [$p['registration']['enabled'], $p['registration']['paused']]);

		$event = $this->event(12);
		$event->setWebVisibility(Event::WEB_TAG);
		$event->setWebTags(WebTags::normalize(' Minis, große  Fahrt,minis'));
		$p = $this->pushed($event);
		$this->assertSame(['visibility' => 'tag', 'tags' => ['minis', 'große fahrt']], $p['website']);
		$this->assertSame('draft', $p['status'], 'hidden by plugins that do not know tags');
		$this->assertSame('published', $event->getStatus(), 'still published in Nextcloud');
	}

	public function testSwitchedOffRegistrationIsAPauseForOlderPlugins(): void {
		$event = $this->event(12);
		$event->setRegOffAt(time());
		$p = $this->pushed($event);
		$this->assertSame([false, true], [$p['registration']['enabled'], $p['registration']['paused']]);
		$this->assertArrayNotHasKey('status', $p);
	}

	public function testTags(): void {
		$this->assertNull(WebTags::normalize(' , '));
		$this->assertSame([], WebTags::split(null));
		$this->assertSame(['2027', 'u-18'], WebTags::split(WebTags::normalize('2027, U-18')));
		foreach (['a"]', '[x]', '<b>', str_repeat('a', 41), implode(',', range(1, 21))] as $bad) {
			try {
				WebTags::normalize($bad);
				$this->fail($bad);
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
		}
	}
}
