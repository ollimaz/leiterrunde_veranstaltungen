<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\AppInfo\Application;
use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Service\ChildService;
use OCA\LeiterrundeVeranstaltungen\Service\FamilyMergeService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ChildrenController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private ChildService $children,
		private FamilyMergeService $merge,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	public function update(int $id, string $first_name = '', string $last_name = '', string $birthdate = ''): JSONResponse {
		return $this->wrap(function () use ($id, $first_name, $last_name, $birthdate) {
			$this->perm->require('families.write');
			return $this->children->update($id, $first_name, $last_name, $birthdate)->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('families.write');
			$this->children->delete($id);
			return ['ok' => true];
		});
	}

	/** The child from_id of the same family becomes part of this one. */
	#[NoAdminRequired]
	public function merge(int $id, int $from_id = 0): JSONResponse {
		return $this->wrap(function () use ($id, $from_id) {
			$this->perm->require('families.write');
			return $this->merge->mergeChildren($from_id, $id)->jsonSerialize();
		});
	}

	/** Into the family guardian_id, or into a new one when only the contact data is given. */
	#[NoAdminRequired]
	public function move(int $id, ?int $guardian_id = null, string $name = '', string $email = '', string $mobile = '', bool $consent = false): JSONResponse {
		return $this->wrap(function () use ($id, $guardian_id, $name, $email, $mobile, $consent) {
			$this->perm->require('families.write');
			$target = $guardian_id !== null
				? $this->children->move($id, $guardian_id)
				: $this->children->split($id, ['name' => $name, 'email' => $email, 'mobile' => $mobile], $consent);
			return ['guardian_id' => $target->getId()];
		});
	}
}
