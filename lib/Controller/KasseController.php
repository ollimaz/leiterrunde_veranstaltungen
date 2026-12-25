<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller;

use OCA\LeiterrundeVeranstaltungen\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * The till. A page of its own without the frame of Nextcloud, so that the
 * service worker can keep all of it on the laptop and open it without internet.
 * The page holds no personal data, that comes from the API.
 */
class KasseController extends Controller {
	public function __construct(
		IRequest $request,
		private IURLGenerator $urls,
		private IAppManager $apps,
		private IFactory $l10n,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** @return array{style: string, script: string} */
	private function assets(): array {
		$version = '?v=' . rawurlencode($this->apps->getAppVersion(Application::APP_ID));
		return [
			'style' => $this->urls->linkTo(Application::APP_ID, 'css/kasse.css') . $version,
			'script' => $this->urls->linkTo(Application::APP_ID, 'js/kasse.mjs') . $version,
		];
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$language = $this->l10n->findLanguage(Application::APP_ID);
		$file = $this->apps->getAppPath(Application::APP_ID) . '/l10n/' . basename($language) . '.json';
		$texts = is_file($file) ? (json_decode((string)file_get_contents($file), true)['translations'] ?? []) : [];
		$response = new TemplateResponse(Application::APP_ID, 'kasse', $this->assets() + [
			'language' => str_replace('_', '-', $language),
			'config' => [
				'texts' => (object)$texts,
				'api' => $this->urls->linkToRoute(Application::APP_ID . '.page.index') . 'api',
				'token' => $this->urls->linkToRoute('core.CSRFToken.index'),
				'login' => $this->urls->linkToRoute('core.login.showLoginForm'),
				'app' => $this->urls->linkToRoute(Application::APP_ID . '.page.index'),
				'worker' => $this->urls->linkToRoute(Application::APP_ID . '.kasse.worker'),
			],
		], TemplateResponse::RENDER_AS_BLANK);
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedWorkerSrcDomain("'self'");
		$response->setContentSecurityPolicy($policy);
		return $response;
	}

	/** The service worker. It only covers the addresses below /kasse/. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function worker(): DataDisplayResponse {
		$config = json_encode([
			'version' => $this->apps->getAppVersion(Application::APP_ID),
			'page' => $this->urls->linkToRoute(Application::APP_ID . '.kasse.index'),
			'assets' => array_values($this->assets()),
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$script = (string)file_get_contents($this->apps->getAppPath(Application::APP_ID) . '/js/kasse-worker.js');
		$response = new DataDisplayResponse('const CONFIG = ' . $config . ";\n" . $script, 200, [
			'Content-Type' => 'application/javascript; charset=utf-8',
			'Cache-Control' => 'no-cache',
		]);
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedConnectDomain("'self'");
		$response->setContentSecurityPolicy($policy);
		return $response;
	}
}
