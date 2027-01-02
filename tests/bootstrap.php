<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

if (!interface_exists(\OCP\IAppConfig::class)) {
	eval('namespace OCP; interface IAppConfig { public function getValueString(string $app, string $key, string $default = "", bool $lazy = false): string; public function setValueString(string $app, string $key, string $value, bool $sensitive = false): void; }');
	eval('namespace OCP; interface IGroupManager { public function groupExists(string $gid): bool; }');
	eval('namespace OCP\AppFramework; class App {}');
	eval('namespace OCP\AppFramework\Bootstrap; interface IBootstrap {} interface IRegistrationContext {} interface IBootContext {}');
	eval('namespace OCP\EventDispatcher; class Event {} interface IEventDispatcher { public function dispatchTyped(object $event): void; }');
	eval('namespace OCP; interface IUser { public function getUID(): string; }');
	eval('namespace OCP; interface IL10N { public function t(string $text, array $parameters = []): string; public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string; public function l(string $type, $data = null, array $options = []); }');
	eval('namespace OCP\Mail; interface IMessage { public function setTo(array $addresses): \OCP\Mail\IMessage; public function setSubject(string $subject): \OCP\Mail\IMessage; public function setPlainBody(string $body): \OCP\Mail\IMessage; } interface IMailer { public function createMessage(): \OCP\Mail\IMessage; public function send(\OCP\Mail\IMessage $message): array; }');
	eval('namespace Psr\Log; interface LoggerInterface { public function warning($message, array $context = []): void; public function error($message, array $context = []): void; public function info($message, array $context = []): void; }');
}


if (!interface_exists(\OCP\IUser::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper {} abstract class Entity {}');
	eval('namespace OCP; interface IUser { public function getUID(): ?string; public function getEMailAddress(): ?string; public function getDisplayName(): string; }');
	eval('namespace OCP; interface IL10N { public function t(string $text, array $parameters = []): string; public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string; public function l(string $type, $data = null, array $options = []); }');
	eval('namespace OCP; interface IAppConfig { public function getValueString(string $app, string $key, string $default = "", bool $lazy = false): string; public function setValueString(string $app, string $key, string $value, bool $sensitive = false): void; }');
	eval('namespace OCP; interface IConfig { public function getAppValue(string $app, string $key, string $default = ""): string; public function getUserValue(string $uid, string $app, string $key, string $default = ""): string; }');
	eval('namespace OCP\\AppFramework; class App {}');
	eval('namespace OCP\\AppFramework\\Bootstrap; interface IBootstrap {} interface IRegistrationContext {} interface IBootContext {}');
	eval('namespace OCP\\EventDispatcher; class Event {} interface IEventDispatcher { public function dispatchTyped(object $event): void; }');
}

if (!interface_exists(\OCP\IConfig::class)) {
	eval('namespace OCP; interface IConfig { public function getSystemValueBool(string $key, bool $default = false): bool; public function getSystemValueString(string $key, string $default = ""): string; }');
}

if (!interface_exists(\OCP\IRequest::class)) {
	eval('namespace OCP; interface IRequest { public function getParams(): array; public function getParam(string $key, mixed $default = null): mixed; public function getHeader(string $name): string; }');
}

if (!class_exists(\OCP\AppFramework\Controller::class)) {
	eval('namespace OCP\AppFramework; abstract class Controller {
		protected string $appName;
		protected \OCP\IRequest $request;
		public function __construct(string $appName, \OCP\IRequest $request) {
			$this->appName = $appName;
			$this->request = $request;
		}
	}');
	eval('namespace OCP\AppFramework\Http; class Http {
		public const STATUS_OK = 200;
		public const STATUS_CREATED = 201;
		public const STATUS_BAD_REQUEST = 400;
		public const STATUS_FORBIDDEN = 403;
		public const STATUS_NOT_FOUND = 404;
		public const STATUS_INTERNAL_SERVER_ERROR = 500;
	} class JSONResponse {
		private mixed $data;
		private int $status;
		private array $throttleMetadata = [];
		public function __construct(mixed $data = [], int $statusCode = Http::STATUS_OK) {
			$this->data = $data;
			$this->status = $statusCode;
		}
		public function getData(): mixed { return $this->data; }
		public function getStatus(): int { return $this->status; }
		public function throttle(array $metadata = []): void { $this->throttleMetadata = $metadata; }
		public function getThrottleMetadata(): array { return $this->throttleMetadata; }
	}');
}

if (!class_exists(\OCP\AppFramework\Db\QBMapper::class)) {
	eval('namespace OCP\AppFramework\Db;
		abstract class Entity {
			public ?int $id = null;
			private array $fieldTypes = [];
			protected function addType(string $fieldName, string $type): void { $this->fieldTypes[$fieldName] = $type; }
			public function getId(): ?int { return $this->id; }
			public function setId(int $id): void { $this->id = $id; }
			public function __call(string $name, array $args) {
				if (str_starts_with($name, "set")) {
					$this->{lcfirst(substr($name, 3))} = $args[0] ?? null;
					return null;
				}
				if (str_starts_with($name, "get")) {
					return $this->{lcfirst(substr($name, 3))} ?? null;
				}
				throw new \BadMethodCallException($name);
			}
		}
		abstract class QBMapper {
			public function __construct(...$args) {}
			public function getTableName(): string { return ""; }
			public function insert(Entity $entity): Entity { return $entity; }
			public function update(Entity $entity): Entity { return $entity; }
			public function delete(Entity $entity): Entity { return $entity; }
		}');
}

if (!interface_exists(\OCP\Http\Client\IClientService::class)) {
	eval('namespace OCP\Http\Client; interface IResponse { public function getBody(); public function getStatusCode(): int; } interface IClient { public function post(string $uri, array $options = []): IResponse; public function get(string $uri, array $options = []): IResponse; } interface IClientService { public function newClient(): IClient; }');
}

if (!interface_exists(\OCP\Files\File::class)) {
	eval('namespace OCP\Files; interface File { public function getContent(): string; public function getSize(bool $includeMounts = true): int|float; }');
}

spl_autoload_register(static function (string $class): void {
	foreach (['OCA\\LeiterrundeVeranstaltungen\\' => __DIR__ . '/../lib/', 'OCA\\Leiterrunde\\' => __DIR__ . '/../../leiterrunde/lib/'] as $prefix => $dir) {
		if (str_starts_with($class, $prefix)) {
			$file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			if (is_file($file)) {
				require_once $file;
			}
		}
	}
});

if (!class_exists(\OCP\Defaults::class)) {
	eval('namespace OCP; class Defaults { public function getName(): string { return "Kolpingjugend"; } }');
}

if (!interface_exists(\OCP\Migration\IRepairStep::class)) {
	eval('namespace OCP\Migration; interface IOutput { public function info($message); public function warning($message); } interface IRepairStep { public function getName(); public function run(IOutput $output); }');
}

if (!class_exists(\OCP\BackgroundJob\TimedJob::class)) {
	eval('namespace OCP\AppFramework\Utility; interface ITimeFactory {}');
	eval('namespace OCP\BackgroundJob; abstract class TimedJob { public function __construct($time) {} protected function setInterval(int $seconds): void {} abstract protected function run($argument): void; }');
}

if (!interface_exists(\OCP\App\IAppManager::class)) {
	eval('namespace OCP\App; interface IAppManager { public function isInstalled($appId); }');
}

if (!interface_exists(\OCP\Share\IManager::class)) {
	eval('namespace OCP; class Constants { public const PERMISSION_READ = 1; public const PERMISSION_CREATE = 4; public const PERMISSION_SHARE = 16; } class HintException extends \Exception { public function getHint(): string { return $this->getMessage(); } } interface IURLGenerator { public function linkToRouteAbsolute(string $routeName, array $arguments = []): string; public function getAbsoluteURL(string $url): string; public function imagePath(string $appName, string $file): string; }');
	eval('namespace OCP\Files; class NotFoundException extends \Exception {} class NotPermittedException extends \Exception {} interface Folder { public function nodeExists($path); public function get($path); public function newFolder($path); public function getId(); public function getMountPoint(); } interface IRootFolder { public function getUserFolder($userId); }');
	eval('namespace OCP\Share\Exceptions; class ShareNotFound extends \Exception {}');
	eval('namespace OCP\Share; interface IShare { public const TYPE_LINK = 3; public function setNode($node); public function getNode(); public function getNodeId(); public function setShareType($type); public function getShareType(); public function setSharedBy($uid); public function setPermissions($permissions); public function getPermissions(); public function setLabel($label); public function setNote($note); public function setHideDownload(bool $hide); public function getToken(); public function getFullId(); } interface IManager { public function newShare(); public function createShare(IShare $share); public function deleteShare(IShare $share); public function getShareById($id); }');
}

if (!interface_exists(\OCP\IUserManager::class)) {
	eval('namespace OCP; interface IUserManager { public function getDisplayName(string $uid): ?string; }');
}
if (!interface_exists(\OCP\Notification\IManager::class)) {
	eval('namespace OCP\Notification; class AlreadyProcessedException extends \RuntimeException {} class UnknownNotificationException extends \InvalidArgumentException {} interface INotifier {} interface INotification { public function setApp(string $app): self; public function getApp(): string; public function setUser(string $user): self; public function getUser(): string; public function setDateTime(\DateTime $dateTime): self; public function setObject(string $type, string $id): self; public function getObjectId(): string; public function getSubjectParameters(): array; public function setSubject(string $subject, array $parameters = []): self; public function getSubject(): string; public function setParsedSubject(string $subject): self; public function setParsedMessage(string $message): self; public function setIcon(string $icon): self; public function setLink(string $link): self; } interface IManager { public function createNotification(): INotification; public function notify(INotification $notification): void; public function markProcessed(INotification $notification): void; public function defer(): bool; public function flush(): void; }');
}

if (!class_exists(\OCP\AppFramework\Db\DoesNotExistException::class)) {
	eval('namespace OCP\AppFramework\Db; class DoesNotExistException extends \Exception {}');
}

if (!interface_exists(\OCP\L10N\IFactory::class)) {
	eval('namespace OCP\L10N; interface IFactory { public function get($app, $lang = null, $locale = null); }');
}

if (!interface_exists(\OCP\ICacheFactory::class)) {
	eval('namespace OCP; interface ICache { public function get($key); public function set($key, $value, $ttl = 0); } interface ICacheFactory { public function createDistributed(string $prefix = ""): ICache; }');
}
