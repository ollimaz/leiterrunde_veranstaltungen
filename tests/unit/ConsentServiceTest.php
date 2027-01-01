<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\ConsentText;
use OCA\LeiterrundeVeranstaltungen\Db\ConsentTextMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Registration;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCA\LeiterrundeVeranstaltungen\Migration\MovePhotoConsent;
use OCA\LeiterrundeVeranstaltungen\Migration\ResendConsents;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCA\LeiterrundeVeranstaltungen\Service\PhotoConsent;
use OCA\LeiterrundeVeranstaltungen\Service\TaskNames;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class ConsentServiceTest extends TestCase {
	private const PHOTO = ['key' => 'photo_consent', 'label' => 'Fotoerlaubnis', 'type' => 'select', 'required' => true, 'options' => ['ja', 'nein', 'nur intern']];
	private const ALLERGIES = ['key' => 'allergies', 'label' => 'Allergien', 'type' => 'text', 'required' => false];

	/** @var array<string, string> */
	private array $config = [];
	/** @var array<string, string> */
	private array $texts = [];
	/** @var array<string, array> names from the task list of the core app */
	private array $names = [];
	private int $resent = 0;

	private function appConfig(): IAppConfig {
		$c = $this->createStub(IAppConfig::class);
		$c->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = '') => $this->config[$key] ?? $default);
		$c->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value) {
			$this->config[$key] = $value;
			return true;
		});
		return $c;
	}

	private function service(): ConsentService {
		$texts = $this->createStub(ConsentTextMapper::class);
		$texts->method('remember')->willReturnCallback(function (string $version, string $content): void {
			$this->texts[$version] = $content;
		});
		$texts->method('findVersion')->willReturnCallback(function (string $version): ?ConsentText {
			$t = new ConsentText();
			$t->setContent($this->texts[$version] ?? '');
			return isset($this->texts[$version]) ? $t : null;
		});
		$names = $this->getMockBuilder(TaskNames::class)->onlyMethods(['all'])->getMock();
		$names->method('all')->willReturnCallback(fn () => $this->names);
		$events = $this->createStub(\OCA\LeiterrundeVeranstaltungen\Db\EventMapper::class);
		$events->method('markPublishedForSync')->willReturnCallback(function (): void { $this->resent++; });
		return new ConsentService(new ModuleConfigService($this->appConfig(), $this->createStub(IConfig::class)), $texts, $names, $events);
	}

	private static function event(array $fields = [], int $id = 1): Event {
		$e = new Event();
		$e->setId($id);
		$e->setRegFields((string)json_encode($fields));
		return $e;
	}

	private static function reg(array $data = [], int $id = 1): Registration {
		$r = new Registration();
		$r->setId($id);
		$r->setCreatedAt(1000);
		$r->setUpdatedAt(2000);
		$r->setData((string)json_encode((object)$data));
		return $r;
	}

	public function testNamesInThePrivacyNoticeComeFromTheTaskList(): void {
		$this->names = ['vorstand' => ['title' => 'Vorstand', 'names' => ['Anna A', 'Ben B', 'Cleo C']]];
		$s = $this->service();
		$this->assertTrue($s->save(['privacy_text' => 'Vorstand: {vorstand}. Datenschutz: {datenschutz}. {Vorstand}']));
		$this->assertSame('Vorstand: Anna A, Ben B und Cleo C. Datenschutz: zurzeit nicht besetzt. Anna A, Ben B und Cleo C', $s->privacyPage()['text']);
		$this->assertSame('Vorstand: {vorstand}. Datenschutz: {datenschutz}. {Vorstand}', $s->settings()['privacy_text']);
		$before = $s->forEvent(self::event())['version'];

		$this->config['consent_terms_push'] = '';
		$this->assertFalse($s->refreshNames());
		$this->assertSame('', $this->config['consent_terms_push']);

		$this->names['vorstand']['names'] = ['Dana D'];
		$this->assertTrue($s->refreshNames());
		$this->assertSame('1', $this->config['consent_terms_push']);
		$this->assertFalse($s->refreshNames());
		$this->assertStringContainsString('Vorstand: Dana D.', $s->forEvent(self::event())['privacy_text']);
		$this->assertNotSame($before, $s->forEvent(self::event())['version']);

		// Saving the same text again also has to notice new names.
		$this->names['vorstand']['names'] = ['Emil E'];
		$this->assertTrue($s->save(['privacy_text' => $s->settings()['privacy_text']]));
	}

	public function testTextsWithoutPlaceholdersNeverChangeByThemselves(): void {
		$s = $this->service();
		$s->save(['privacy_text' => 'Text { a } {}', 'terms_text' => '{vorstand}']);
		$this->assertSame('Text { a } {}', $s->privacyPage()['text']);
		$this->assertSame('{vorstand}', $s->termsPage()['text']);
		$this->assertFalse($s->refreshNames());
	}

	public function testOnlyClearQuestionsForPhotosAreRecognized(): void {
		$select = static fn (string $label, array $options) => ['key' => 'x', 'label' => $label, 'type' => 'select', 'options' => $options];
		$this->assertTrue(PhotoConsent::isField(self::PHOTO));
		$this->assertTrue(PhotoConsent::isField($select('Dürfen wir Bilder verwenden?', ['Ja', 'Nein'])));
		$this->assertTrue(PhotoConsent::isField($select('Foto-Freigabe', ['Ja, auch öffentlich', 'Ja, nur intern', 'Nein'])));
		$this->assertFalse(PhotoConsent::isField($select('Foto-Workshop', ['Ja', 'Nein'])));
		$this->assertFalse(PhotoConsent::isField($select('Fotoerlaubnis', ['Ja', 'Nein', 'Bitte anrufen'])));
		$this->assertFalse(PhotoConsent::isField(['key' => 'x', 'label' => 'Fotoerlaubnis', 'type' => 'text']));
	}

	public function testAPlainYesOnlyMeansPublicIfThereWasAnInternalChoice(): void {
		$this->assertSame('public', PhotoConsent::answer('ja', true));
		$this->assertSame('internal', PhotoConsent::answer('Ja', false));
		$this->assertSame('internal', PhotoConsent::answer('Ja, nur intern', true));
		$this->assertSame('no', PhotoConsent::answer('Nein', true));
		$this->assertNull(PhotoConsent::answer('vielleicht', true));
		foreach (PhotoConsent::LABELS as $id => $label) {
			$this->assertSame($id, PhotoConsent::answer($label, true));
		}
	}

	public function testPushNamesOnlyWhatThereIs(): void {
		$c = $this->service()->forEvent(self::event([self::ALLERGIES, ['key' => 'dietary', 'label' => 'Essen', 'type' => 'text']]));
		$this->assertNull($c['terms']);
		$this->assertSame(['allergies'], $c['health']['fields']);
		$this->assertSame(['public', 'internal'], array_column($c['photos']['options'], 'id'));
		$this->assertArrayHasKey($c['version'], $this->texts);
	}

	public function testANewWordingGetsANewVersionAndAnEventCanHaveItsOwnTerms(): void {
		$s = $this->service();
		$before = $s->forEvent(self::event())['version'];
		$this->assertTrue($s->save(['terms_text' => "Regeln\r\nfür alle"]));
		$this->assertFalse($s->save(['terms_text' => "Regeln\nfür alle"]));
		$all = $s->forEvent(self::event());
		$this->assertSame("Regeln\nfür alle", $all['terms']['text']);
		$this->assertNotSame($before, $all['version']);
		$own = self::event();
		$own->setTermsUrl('https://example.org/lager.pdf');
		$this->assertSame(['https://example.org/lager.pdf', ''], [$s->forEvent($own)['terms']['url'], $s->forEvent($own)['terms']['text']]);
	}

	public function testPrivacyNoticeAsTextIsSentApartAndALinkWins(): void {
		$s = $this->service();
		$this->assertArrayNotHasKey('privacy_text', $s->forEvent(self::event()));
		$this->assertTrue($s->save(['privacy_text' => "## Wer\r\nWir"]));
		$this->assertSame('1', $this->config['consent_terms_push']);
		$this->assertSame('', $this->config['consent_terms_notice'] ?? '', 'no email to families');
		$c = $s->forEvent(self::event());
		$this->assertSame(["## Wer\nWir", ''], [$c['privacy_text'], $c['privacy']['url']]);
		$this->assertArrayNotHasKey('text', $c['privacy'], 'older plugins would show it as conditions');
		$this->assertSame("## Wer\nWir", json_decode($this->texts[$c['version']], true)['privacy_text']);
		$this->assertSame("## Wer\nWir", $s->privacyPage()['text']);
		$s->save(['privacy_text' => 'x', 'privacy_url' => 'https://example.org/d']);
		$this->assertSame('', $s->privacyPage()['text']);
		$this->assertArrayNotHasKey('privacy_text', $s->forEvent(self::event()));
	}

	public function testOnlyARealChangeOfTheTermsAsksToInformFamilies(): void {
		$s = $this->service();
		$s->save(['terms_text' => 'Alt']);
		$this->assertSame(['', '1'], [$this->config['consent_terms_notice'], $this->config['consent_terms_push']]);
		$old = $s->forEvent(self::event())['version'];
		$s->save(['terms_text' => 'Alt', 'privacy_url' => 'https://example.org/d']);
		$this->assertSame('', $this->config['consent_terms_notice']);
		$s->save(['terms_text' => 'Neu']);
		$this->assertSame('open', $this->config['consent_terms_notice']);
		$new = $s->forEvent(self::event())['version'];
		$saw = static function (array $consents) use ($s): bool {
			$r = self::reg();
			$r->setConsents((string)json_encode($consents));
			return $s->sawCurrentTerms($r);
		};
		$this->assertFalse($saw(['version' => $old, 'terms' => true]));
		$this->assertFalse($saw(['version' => $new]));
		$this->assertFalse($saw(['version' => str_repeat('0', 32), 'terms' => true]));
		$this->assertTrue($saw(['version' => $new, 'terms' => true]));
		$this->assertFalse($s->sawCurrentTerms(self::reg()));
		$this->assertSame('Neu', $s->termsPage()['text']);
		$s->save(['terms_text' => 'Neu', 'terms_url' => 'https://example.org/t.pdf']);
		$this->assertSame('', $s->termsPage()['text']);
	}

	public function testAddressesHaveToBeWebAddresses(): void {
		$this->assertSame('', ConsentService::url(null));
		foreach (['javascript:alert(1)', 'example.org', 'https://a b', 'https://x"onclick='] as $bad) {
			try {
				ConsentService::url($bad);
				$this->fail($bad);
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus());
			}
		}
	}

	public function testOldPluginsStillAskForThePhotosOnce(): void {
		$fields = ConsentService::withPhotoField([self::ALLERGIES, self::PHOTO]);
		$this->assertSame(['allergies', 'photo_consent'], array_column($fields, 'key'));
		$this->assertSame(['Ja, auch öffentlich', 'Nur intern'], $fields[1]['options']);
	}

	public function testReceivesTheAnswersOfTheWebsite(): void {
		$r = self::reg();
		$version = str_repeat('a', 32);
		$this->service()->receive($r, ['consents' => ['version' => $version, 'at' => 1500, 'terms' => true, 'privacy' => true, 'health' => 'yes', 'photos' => 'no', 'more' => 1]], self::event());
		$this->assertSame('no', $r->getPhotoConsent());
		$this->assertSame(['at' => 1500, 'version' => $version, 'terms' => true, 'privacy' => true, 'photos' => 'no'], json_decode($r->getConsents(), true));
	}

	public function testUnclearAnswersCountAsNotAgreedAndNeverRefuse(): void {
		$r = self::reg();
		$this->service()->receive($r, ['consents' => ['version' => '<b>', 'at' => 'x', 'terms' => 1, 'photos' => 'maybe', 'privacy_url' => 'javascript:1']], self::event());
		$this->assertNull($r->getPhotoConsent());
		$this->assertSame(['at'], array_keys(json_decode($r->getConsents(), true)));
	}

	public function testARepeatedTransferKeepsWhatTheTeamNoted(): void {
		$r = self::reg();
		$reg = ['consents' => ['photos' => 'public']];
		$this->service()->receive($r, $reg, self::event());
		ConsentService::change($r, 'no', 'olli', 3000);
		$this->service()->receive($r, $reg, self::event());
		$this->assertSame('no', $r->getPhotoConsent());
		$this->assertSame(['at' => 3000, 'by' => 'olli'], json_decode($r->getConsents(), true)['photo_changed']);
	}

	public function testAnswersOfAnOldPluginMoveToo(): void {
		$this->config[ConsentService::MOVED_KEYS] = '{"bilder":false}';
		$a = self::reg(['photo_consent' => 'Nur intern', 'essen' => 'alles']);
		$this->service()->receive($a, [], self::event());
		$this->assertSame(['internal', '{"essen":"alles"}'], [$a->getPhotoConsent(), $a->getData()]);
		$b = self::reg(['bilder' => 'Ja']);
		$this->service()->receive($b, [], self::event());
		$this->assertSame(['internal', '{}'], [$b->getPhotoConsent(), $b->getData()]);
	}

	/** @param Event[] $events @param array<int, Registration[]> $regs */
	private function migrate(array $events, array $regs): array {
		$saved = ['events' => [], 'regs' => []];
		$em = $this->createStub(EventMapper::class);
		$em->method('findAll')->willReturn($events);
		$em->method('update')->willReturnCallback(function (Event $e) use (&$saved) {
			$saved['events'][] = $e->getId();
			return $e;
		});
		$rm = $this->createStub(RegistrationMapper::class);
		$rm->method('findForEvent')->willReturnCallback(static fn (int $id) => $regs[$id] ?? []);
		$rm->method('update')->willReturnCallback(function (Registration $r) use (&$saved) {
			$saved['regs'][] = $r->getId();
			return $r;
		});
		(new MovePhotoConsent($this->appConfig(), $em, $rm))->run($this->createStub(\OCP\Migration\IOutput::class));
		return $saved;
	}

	public function testAChangedWordingIsSentToTheWebsiteOnce(): void {
		$em = $this->createMock(EventMapper::class);
		$em->expects($this->once())->method('markPublishedForSync');
		$step = new ResendConsents(new ModuleConfigService($this->appConfig(), $this->createStub(IConfig::class)), $em);
		$step->run($this->createStub(\OCP\Migration\IOutput::class));
		$step->run($this->createStub(\OCP\Migration\IOutput::class));
	}

	public function testMovesFieldsAndAnswersOnce(): void {
		$own = ['key' => 'bildrechte', 'label' => 'Bildrechte: Zustimmung', 'type' => 'select', 'options' => ['Ja', 'Nein']];
		$this->config = [
			'event_templates' => (string)json_encode(['lager' => ['label' => 'Lager', 'reg_fields' => [self::PHOTO, self::ALLERGIES]]]),
			'event_reg_field_sets' => (string)json_encode(['day_core' => ['label' => 'Tag', 'fields' => [self::PHOTO]]]),
			'default_reg_fields' => (string)json_encode([$own]),
		];
		$events = [self::event([self::ALLERGIES, self::PHOTO], 1), self::event([$own], 2), self::event([self::ALLERGIES], 3)];
		$regs = [
			1 => [self::reg(['photo_consent' => 'ja', 'allergies' => 'Nüsse'], 11), self::reg(['allergies' => 'keine'], 12)],
			2 => [self::reg(['bildrechte' => 'Ja'], 21), self::reg(['bildrechte' => 'Nein'], 22)],
			3 => [self::reg(['photo_consent' => 'nein'], 31)],
		];
		$this->assertSame(['events' => [1, 2], 'regs' => [11, 21, 22, 31]], $this->migrate($events, $regs));

		$this->assertSame(['public', '{"allergies":"Nüsse"}', 2000], [$regs[1][0]->getPhotoConsent(), $regs[1][0]->getData(), $regs[1][0]->getUpdatedAt()]);
		$this->assertNull($regs[1][1]->getPhotoConsent());
		$this->assertSame(['internal', 'no', 'no'], [$regs[2][0]->getPhotoConsent(), $regs[2][1]->getPhotoConsent(), $regs[3][0]->getPhotoConsent()]);
		$this->assertSame('Ja', json_decode($regs[2][0]->getConsents(), true)['photo_text']);
		$this->assertSame(['allergies'], array_column(json_decode($events[0]->getRegFields(), true), 'key'));
		$this->assertSame(['allergies'], array_column(json_decode($this->config['event_templates'], true)['lager']['reg_fields'], 'key'));
		$this->assertSame([], json_decode($this->config['event_reg_field_sets'], true)['day_core']['fields']);
		$this->assertSame('[]', $this->config['default_reg_fields']);
		$this->assertSame(['photo_consent' => true, 'bildrechte' => false], json_decode($this->config[ConsentService::MOVED_KEYS], true));

		$later = self::event([self::PHOTO], 4);
		$this->assertSame(['events' => [], 'regs' => []], $this->migrate([$later], []));
	}

	public function testANewNameIsNoNewPrivacyNotice(): void {
		$this->names = ['vorstand' => ['title' => 'Vorstand', 'names' => ['Anna A']]];
		$s = $this->service();
		$s->save(['privacy_text' => 'Vorstand: Anna A']);
		$this->assertSame('', $this->config['consent_privacy_notice'] ?? '', 'the first text is no change');
		$r = self::reg();
		$r->setConsents((string)json_encode(['privacy' => true, 'version' => $s->forEvent(self::event())['version']]));
		$this->assertTrue($s->sawCurrentPrivacy($r));
		$this->config['consent_privacy_changed_at'] = '5';

		$s->save(['privacy_text' => 'Vorstand: {vorstand}']);
		$this->assertSame('', $this->config['consent_privacy_notice'] ?? '', 'families read the same as before');
		$later = self::reg();
		$later->setConsents((string)json_encode(['privacy' => true, 'version' => $s->forEvent(self::event())['version']]));

		$this->config['consent_privacy_changed_at'] = '5';
		$this->names['vorstand']['names'] = ['Ben B', 'Cleo C'];
		$this->resent = 0;
		$this->assertTrue($s->refreshNames());
		$this->assertSame(1, $this->resent);
		$this->assertSame(['', '5'], [$this->config['consent_privacy_notice'] ?? '', $this->config['consent_privacy_changed_at']]);
		$r->setConsents((string)json_encode(['privacy' => true, 'version' => $s->forEvent(self::event())['version']]));
		$this->names['vorstand']['names'] = ['Dana D'];
		$this->assertTrue($s->sawCurrentPrivacy($r), 'only the name is different');

		$s->save(['privacy_text' => 'Vorstand: {vorstand}. Neu: Hosting']);
		$this->assertSame('open', $this->config['consent_privacy_notice']);
		$this->assertFalse($s->sawCurrentPrivacy($r));
		$this->assertFalse($s->sawCurrentPrivacy(self::reg()), 'nothing is known about the wording');
		$s->save([]);
		$this->assertSame('', $this->config['consent_privacy_notice']);
	}
}
