<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\MemberMapper;
use OCA\LeiterrundeVeranstaltungen\Service\MemberListService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** The association's own member list with member numbers. */
class MembersController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private MemberMapper $mapper,
		private MemberListService $service,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('presale.verify');
			return array_map(static fn ($m) => $m->jsonSerialize(), $this->mapper->findAll());
		});
	}

	#[NoAdminRequired]
	public function import(string $text = '', bool $replace = false): JSONResponse {
		return $this->wrap(function () use ($text, $replace) {
			$this->perm->require('presale.verify');
			return $this->service->import($text, $replace);
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('presale.verify');
			$this->service->delete($id);
			return ['ok' => true];
		});
	}
}
