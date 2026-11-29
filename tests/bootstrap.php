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
	eval('namespace OCP; interface IL10N { public function t(string $text, array $parameters = []): string; public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string; }');
}


if (!interface_exists(\OCP\IUser::class)) {
	eval('namespace OCP\\AppFramework\\Db; abstract class QBMapper {} abstract class Entity {}');
	eval('namespace OCP; interface IUser { public function getUID(): ?string; public function getEMailAddress(): ?string; public function getDisplayName(): string; }');
	eval('namespace OCP; interface IL10N { public function t(string $text, array $parameters = []): string; public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string; }');
	eval('namespace OCP; interface IAppConfig { public function getValueString(string $app, string $key, string $default = "", bool $lazy = false): string; public function setValueString(string $app, string $key, string $value, bool $sensitive = false): void; }');
	eval('namespace OCP; interface IConfig { public function getAppValue(string $app, string $key, string $default = ""): string; public function getUserValue(string $uid, string $app, string $key, string $default = ""): string; }');
	eval('namespace OCP\\AppFramework; class App {}');
	eval('namespace OCP\\AppFramework\\Bootstrap; interface IBootstrap {} interface IRegistrationContext {} interface IBootContext {}');
	eval('namespace OCP\\EventDispatcher; class Event {} interface IEventDispatcher { public function dispatchTyped(object $event): void; }');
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
