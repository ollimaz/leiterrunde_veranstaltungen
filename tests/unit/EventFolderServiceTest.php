<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IURLGenerator;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventFolderServiceTest extends TestCase {
	private array $config = ['folder_action_enabled' => '1', 'folder_photos_enabled' => '1'];
	/** Paths that exist, with the mount they belong to. */
	private array $tree = ['' => 'home', '/Leiterrunde' => 'team', '/Fotos' => 'photos'];
	private ?int $permissions = null;
	private ?IShare $share = null;
	private mixed $shared = null;

	private function event(string $title = 'Zeltlager'): Event {
		$e = new Event();
		$e->setId(5);
		$e->setTitle($title);
		$e->setStartDate('2027-07-24');
		return $e;
	}

	private function folder(string $path): Folder {
		$f = $this->createStub(Folder::class);
		$f->method('getId')->willReturn(crc32($path));
		$f->method('getMountPoint')->willReturn(new class($this->tree[$path]) {
			public function __construct(private string $name) {
			}
			public function getMountPoint(): string {
				return $this->name;
			}
		});
		$f->method('nodeExists')->willReturnCallback(fn (string $n) => isset($this->tree[$path . '/' . $n]));
		$f->method('get')->willReturnCallback(fn (string $n) => isset($this->tree[$path . '/' . $n]) ? $this->folder($path . '/' . $n) : throw new NotFoundException());
		$f->method('newFolder')->willReturnCallback(function (string $n) use ($path) {
			$this->tree[$path . '/' . $n] = $this->tree[$path];
			return $this->folder($path . '/' . $n);
		});
		return $f;
	}

	private function service(): EventFolderService {
		$root = $this->createStub(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn () => $this->folder(''));
		$shares = $this->createStub(IManager::class);
		$shares->method('newShare')->willReturnCallback(function () {
			$s = $this->createStub(IShare::class);
			$s->method('setNode')->willReturnCallback(function ($node) use ($s) { $this->shared = array_search($node->getId(), array_combine(array_keys($this->tree), array_map(crc32(...), array_keys($this->tree))), true); return $s; });
			foreach (['setShareType', 'setSharedBy', 'setLabel', 'setNote', 'setHideDownload'] as $m) {
				$s->method($m)->willReturnSelf();
			}
			$s->method('setPermissions')->willReturnCallback(function (int $p) use ($s) { $this->permissions = $p; return $s; });
			$s->method('getPermissions')->willReturnCallback(fn () => $this->permissions);
			$s->method('getShareType')->willReturn(IShare::TYPE_LINK);
			$s->method('getToken')->willReturn('abc');
			$s->method('getFullId')->willReturn('ocinternal:1');
			return $s;
		});
		$shares->method('createShare')->willReturnCallback(fn (IShare $s) => $this->share = $s);
		$shares->method('getShareById')->willReturnCallback(fn () => $this->share ?? throw new ShareNotFound());
		$shares->method('deleteShare')->willReturnCallback(function () { $this->share = null; });
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/s/abc');
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $d = '') => $this->config[$k] ?? $d);
		$config->method('set')->willReturnCallback(function (string $k, string $v) { $this->config[$k] = $v; });
		$event = $this->event();
		$events = $this->createStub(EventMapper::class);
		$events->method('find')->willReturn($event);
		$events->method('update')->willReturnArgument(0);
		$events->method('locked')->willReturnCallback(static fn (int $id, callable $fn) => $fn());
		return new EventFolderService($root, $shares, $urls, $config, $events, $this->createStub(AuditService::class), $this->createStub(LoggerInterface::class));
	}

	public function testPathOfAnEvent(): void {
		$this->assertSame(['Leiterrunde', 'Aktionen', '2027', 'Sommer Lager 27'], EventFolderService::segments('/Leiterrunde/Aktionen/{jahr}/{veranstaltung}', $this->event(' Sommer/Lager: "27". ')));
		$this->assertSame(['Fotos', '2027', '5'], EventFolderService::segments('/Fotos/{year}/{event}', $this->event('../..')));
		$this->assertSame(['Fotos', '{jahr}'], EventFolderService::segments('/Fotos/{event}', $this->event('{jahr}')));
	}

	public static function badPaths(): array {
		return [[''], ['/Fotos'], ['/{veranstaltung}/x'], ['/Fotos/2027'], ['/Fotos/../{event}'], ['/Fotos/{x}/{event}'], ['/Fotos/a:b/{event}']];
	}

	#[DataProvider('badPaths')]
	public function testRefusesPathsWithoutTheEventOrOutside(string $path): void {
		$this->expectException(ApiException::class);
		EventFolderService::validPath($path);
	}

	public function testValidPathIsTidied(): void {
		$this->assertSame('/Fotos/{year}/{event}', EventFolderService::validPath(' Fotos//{year}/ {event}/'));
	}

	public function testCreatesTheFolderInTheTeamFolder(): void {
		$e = $this->service()->create($this->event(), EventFolderService::ACTION, 'olli');
		$this->assertSame(crc32('/Leiterrunde/Aktionen/2027/Zeltlager'), $e->getActionFolderId());
	}

	public function testNeverCreatesInPrivateFiles(): void {
		unset($this->tree['/Leiterrunde']);
		try {
			$this->service()->create($this->event(), EventFolderService::ACTION, 'olli');
			$this->fail('no error');
		} catch (ApiException) {
			$this->assertSame(['', '/Fotos'], array_keys($this->tree));
		}
	}

	public function testRefusesAPrivateFolderThatAlreadyExists(): void {
		$this->tree = ['' => 'home', '/Fotos' => 'home', '/Fotos/2027' => 'home', '/Fotos/2027/Zeltlager' => 'home'];
		$this->expectException(ApiException::class);
		$this->service()->openLink($this->event(), EventFolderService::VIEW, 'olli');
	}

	public function testParentsCanOnlyUpload(): void {
		$service = $this->service();
		$e = $service->openLink($this->event(), EventFolderService::UPLOAD, 'olli');
		$this->assertSame(\OCP\Constants::PERMISSION_CREATE, $this->permissions);
		$this->assertSame('https://cloud.example/s/abc', $service->linkUrl($e, EventFolderService::UPLOAD));
		$e = $service->closeLinks($e);
		$this->assertNull($this->share);
		$this->assertNull($service->linkUrl($e, EventFolderService::UPLOAD));
		$this->assertNotNull($e->getPhotoFolderId());
	}

	public function testParentsSeeOnlyTheirOwnFolder(): void {
		$service = $this->service();
		$e = $service->openLink($this->event(), EventFolderService::VIEW, 'olli');
		$this->assertSame(\OCP\Constants::PERMISSION_READ, $this->permissions);
		$this->assertSame('/Fotos/2027/Zeltlager/Für Eltern', $this->shared);
		$this->assertNull($e->getPhotoShareId());
	}

	public function testUploadsGoNextToThatFolder(): void {
		$this->service()->openLink($this->event(), EventFolderService::UPLOAD, 'olli');
		$this->assertSame('/Fotos/2027/Zeltlager/Von Eltern', $this->shared);
	}

	public function testSwitchedOff(): void {
		$this->config['folder_photos_enabled'] = '0';
		$this->expectException(ApiException::class);
		$this->service()->openLink($this->event(), EventFolderService::VIEW, 'olli');
	}
}
