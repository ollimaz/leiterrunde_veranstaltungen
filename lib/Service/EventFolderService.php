<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\HintException;
use OCP\IURLGenerator;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Folders of an event in Files: one for the team, one for photos. Whoever
 * creates them does so with their own rights in a team folder. Parents have no
 * account; they get a link that can only upload. This app never deletes a
 * folder or a photo.
 */
class EventFolderService {
	public const ACTION = 'action';
	public const PHOTOS = 'photos';
	private const PATHS = [
		self::ACTION => '/Leiterrunde/Aktionen/{jahr}/{veranstaltung}',
		self::PHOTOS => '/Fotos/{jahr}/{veranstaltung}',
	];
	private const YEAR = ['{jahr}', '{year}'];
	private const EVENT = ['{veranstaltung}', '{event}'];
	/** Address of an upload link as seen in the browser. Background jobs may not know the right host. */
	private const LINK = 'folder_link';

	public function __construct(
		private IRootFolder $root,
		private IManager $shares,
		private IURLGenerator $urls,
		private ModuleConfigService $config,
		private EventMapper $events,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/* ---- Settings ---- */

	/** @return array<string, array{enabled: bool, path: string}> */
	public function settings(): array {
		$out = [];
		foreach (self::PATHS as $kind => $path) {
			$out[$kind] = ['enabled' => $this->enabled($kind), 'path' => $this->config->get('folder_' . $kind . '_path', $path)];
		}
		return $out;
	}

	public function enabled(string $kind): bool {
		return $this->config->get('folder_' . $kind . '_enabled', '0') === '1';
	}

	public function configure(string $kind, bool $enabled, string $path): void {
		$path = self::validPath($path);
		if (!$enabled && $kind === self::PHOTOS) {
			foreach ($this->events->findAll(PHP_INT_MAX) as $event) {
				$this->closeUpload($event);
			}
		}
		$this->config->set('folder_' . $kind . '_path', $path);
		$this->config->set('folder_' . $kind . '_enabled', $enabled ? '1' : '0');
	}

	/** The event has to be part of the path, or parents would upload into a folder for everything. */
	public static function validPath(string $path): string {
		$parts = array_values(array_filter(array_map('trim', explode('/', $path)), static fn (string $p) => $p !== ''));
		$rest = implode('/', $parts);
		if (mb_strlen($rest) > 400 || count($parts) < 2 || preg_match('/[{}]/', $parts[0])
			|| str_replace(self::EVENT, '', $rest) === $rest
			|| preg_match('/[{}]/', str_replace([...self::YEAR, ...self::EVENT], '', $rest))
			|| array_filter($parts, static fn (string $p) => self::cleanName($p) !== $p) !== []) {
			throw new ApiException('Please enter a path that begins with a folder and contains %s', 422, ['{veranstaltung}']);
		}
		return '/' . $rest;
	}

	/** @return list<string> */
	public static function segments(string $path, Event $event): array {
		$name = self::cleanName($event->getTitle());
		return array_map(static fn (string $p) => self::cleanName(strtr($p, array_fill_keys(self::YEAR, substr($event->getStartDate(), 0, 4))
			+ array_fill_keys(self::EVENT, $name === '' ? (string)$event->getId() : $name))), explode('/', trim($path, '/')));
	}

	/** A name that also works on Windows computers that sync the folder. */
	public static function cleanName(string $name): string {
		$name = (string)preg_replace('/[\p{Cc}\s]+/u', ' ', str_replace(['/', '\\', ':', '|', '*', '?', '"', '<', '>'], ' ', $name));
		return trim(mb_substr(trim($name, ' .'), 0, 80), ' .');
	}

	/* ---- Folders of an event ---- */

	/** What the user sees of the folders; the upload link only for those who manage the event. */
	public function status(Event $event, string $uid, bool $manages): array {
		$out = [];
		foreach ($this->settings() as $kind => $setting) {
			$id = $kind === self::ACTION ? $event->getActionFolderId() : $event->getPhotoFolderId();
			$out[$kind] = [
				'enabled' => $setting['enabled'],
				'planned' => '/' . implode('/', self::segments($setting['path'], $event)),
				'created' => $id !== null,
				'path' => $id === null ? null : $this->pathFor($uid, $id),
				'url' => $id === null ? null : $this->urls->getAbsoluteURL('/index.php/f/' . $id),
			];
		}
		$share = $manages ? $this->share($event) : null;
		$out[self::PHOTOS]['upload'] = $share === null ? null : [
			'url' => $this->link($share),
			// Someone can change the link in Files.
			'visible' => ($share->getPermissions() & Constants::PERMISSION_READ) !== 0,
			'until' => $share->getExpirationDate()?->format('Y-m-d'),
		];
		$out[self::PHOTOS]['upload_lost'] = $manages && $share === null && $event->getPhotoShareId() !== null;
		return $out;
	}

	private function pathFor(string $uid, int $folderId): ?string {
		try {
			$home = $this->root->getUserFolder($uid);
			$node = $home->getFirstNodeById($folderId);
			return $node instanceof Folder ? $home->getRelativePath($node->getPath()) : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** Creates the folder, or uses the one that is already there. */
	public function create(Event $event, string $kind, string $uid): Event {
		$folder = $this->folder($event, $kind, $uid);
		$kind === self::ACTION ? $event->setActionFolderId($folder->getId()) : $event->setPhotoFolderId($folder->getId());
		$event->setUpdatedAt(time());
		$event = $this->events->update($event);
		$this->audit->diff('event', $event->getId(), null, ['_action' => $kind . '_folder_created']);
		return $event;
	}

	private function folder(Event $event, string $kind, string $uid): Folder {
		if (!$this->enabled($kind)) {
			throw new ApiException('These folders are switched off in the settings', 422);
		}
		$home = $this->root->getUserFolder($uid);
		$own = $home->getMountPoint()->getMountPoint();
		$current = $home;
		$path = '';
		foreach (self::segments($this->settings()[$kind]['path'], $event) as $name) {
			$path .= '/' . $name;
			try {
				$next = $current->get($name);
			} catch (NotFoundException) {
				// Never in the private files of a person: nobody else would see it there.
				if ($current->getMountPoint()->getMountPoint() === $own) {
					throw new ApiException('You do not have the team folder "%s". Please check the path in the settings and your access to the folder.', 422, [$path]);
				}
				try {
					$next = $current->newFolder($name);
				} catch (NotPermittedException) {
					throw new ApiException('You may not create the folder "%s"', 403, [$path]);
				}
			} catch (NotPermittedException) {
				throw new ApiException('You may not create the folder "%s"', 403, [$path]);
			}
			if (!$next instanceof Folder) {
				throw new ApiException('"%s" is a file, not a folder', 422, [$path]);
			}
			$current = $next;
		}
		if ($current->getMountPoint()->getMountPoint() === $own) {
			throw new ApiException('"%s" is in your private files. Please choose a team folder in the settings.', 422, [$path]);
		}
		return $current;
	}

	/* ---- Photos from the parents ---- */

	/** Creates the folder if needed, and a link that can upload but shows nothing. */
	public function openUpload(Event $event, string $uid): Event {
		if ($this->share($event) !== null) {
			return $event;
		}
		$event = $this->closeUpload($event); // a link that no longer works, or was changed in Files
		$folder = $this->folder($event, self::PHOTOS, $uid);
		$share = $this->shares->newShare();
		$share->setNode($folder)
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy($uid)
			->setPermissions(Constants::PERMISSION_CREATE)
			->setLabel(mb_substr('Fotos hochladen: ' . $event->getTitle(), 0, 200))
			->setNote('Hier könnt ihr eure Fotos von „' . $event->getTitle() . '“ hochladen. Andere Familien sehen sie nicht.');
		$share->setHideDownload(true);
		try {
			$share = $this->shares->createShare($share);
		} catch (HintException $e) {
			throw new ApiException('Nextcloud does not allow this link: %s', 422, [$e->getHint()]);
		} catch (\Exception $e) {
			throw new ApiException('Nextcloud does not allow this link: %s', 422, [$e->getMessage()]);
		}
		$this->config->set(self::LINK, str_replace($share->getToken(), '{token}', $this->urls->linkToRouteAbsolute('files_sharing.sharecontroller.showShare', ['token' => $share->getToken()])));
		$id = $event->getId();
		// Two people at once: the second link would stay open without anyone knowing it.
		$saved = $this->events->locked($id, function () use ($id, $share, $folder) {
			$event = $this->events->find($id);
			if ($this->share($event) !== null) {
				$this->shares->deleteShare($share);
				return $event;
			}
			$event->setPhotoFolderId($folder->getId());
			$event->setPhotoShareId($share->getFullId());
			$event->setUpdatedAt(time());
			return $this->events->update($event);
		});
		$this->audit->diff('event', $id, null, ['_action' => 'photo_upload_opened']);
		return $saved;
	}

	/** The link stops working; folder and photos stay. */
	public function closeUpload(Event $event): Event {
		if ($event->getPhotoShareId() === null) {
			return $event;
		}
		try {
			$this->shares->deleteShare($this->shares->getShareById($event->getPhotoShareId()));
		} catch (ShareNotFound) {
			// Already deleted in Files, or expired.
		}
		$event->setPhotoShareId(null);
		$event->setUpdatedAt(time());
		$event = $this->events->update($event);
		$this->audit->diff('event', $event->getId(), null, ['_action' => 'photo_upload_closed']);
		return $event;
	}

	/** {fotolink}; null while parents cannot upload. */
	public function uploadUrl(Event $event): ?string {
		$share = $this->share($event);
		return $share === null ? null : $this->link($share);
	}

	private function link(IShare $share): string {
		return str_replace('{token}', (string)$share->getToken(), $this->config->get(self::LINK));
	}

	private function share(Event $event): ?IShare {
		if ($event->getPhotoShareId() === null) {
			return null;
		}
		try {
			$share = $this->shares->getShareById($event->getPhotoShareId());
			$share->getNode(); // fails if the folder is gone, or whoever opened the link lost access to it
			return $share->getShareType() === IShare::TYPE_LINK && ($share->getPermissions() & Constants::PERMISSION_CREATE) !== 0 ? $share : null;
		} catch (ShareNotFound|NotFoundException) {
			return null;
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde photo link not available: ' . $e::class);
			return null;
		}
	}
}
