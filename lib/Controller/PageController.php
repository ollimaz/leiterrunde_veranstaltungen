<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCA\Leiterrunde\Controller\ModulePageController;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;

/**
 * Delegates to the core app's shared page renderer. Must not extend
 * ModulePageController: when the core app is disabled its classes cannot
 * be autoloaded, so the guard has to run before that class is touched.
 */
class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private IAppManager $appManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		if (!$this->appManager->isEnabledForAnyone(Application::CORE_APP_ID)) {
			return new TemplateResponse(Application::APP_ID, 'core-required', [], 'blank');
		}
		Util::addStyle(Application::APP_ID, 'veranstaltungen');
		Util::addScript(Application::CORE_APP_ID, 'lr-common');
		Util::addScript(Application::APP_ID, 'archive', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'consents', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'fields', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'folders', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'website-queue', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'gaps', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'kiosk', Application::CORE_APP_ID);
		Util::addStyle(Application::APP_ID, 'leaflet');
		Util::addScript(Application::APP_ID, 'leaflet', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'locations', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'manual', Application::CORE_APP_ID);
		Util::addScript(Application::CORE_APP_ID, 'calendar', Application::CORE_APP_ID); // how things repeat, see js/meetups.mjs
		Util::addScript(Application::APP_ID, 'meetups', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'schedule', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'team', Application::CORE_APP_ID);
		Util::addScript(Application::APP_ID, 'template-changes', Application::CORE_APP_ID);
		// Finances brings the "Receipts" tab for the event page since 0.0.9.
		if ($this->appManager->isEnabledForUser('leiterrunde_finanzen')
			&& version_compare($this->appManager->getAppVersion('leiterrunde_finanzen'), '0.0.9', '>=')) {
			Util::addScript('leiterrunde_finanzen', 'receipts', Application::CORE_APP_ID);
		}
		$page = (new ModulePageController(Application::APP_ID, $this->request, $this->appManager))->index();
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedImageDomain('https://tile.openstreetmap.org'); // the map of the locations
		$page->setContentSecurityPolicy($csp);
		return $page;
	}
}
