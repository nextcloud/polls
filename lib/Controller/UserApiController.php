<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\PreferencesService;
use OCA\Polls\UserSession;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type PollsSession from \OCA\Polls\ResponseDefinitions
 */
#[OpenAPI(scope: 'deprecated')]
class UserApiController extends BaseApiV2OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private PreferencesService $preferencesService,
		private UserSession $userSession,
		private AppSettings $appSettings,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Write user preferences
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Preferences saved
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param array<string, mixed> $preferences Preferences to save
	 * @return DataResponse<Http::STATUS_OK, array{preferences: array<string, mixed>}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1.0/preferences')]
	public function writePreferences(array $preferences): DataResponse {
		return $this->response(fn () => $this->preferencesService->write($preferences)->jsonSerialize());
	}

	/**
	 * Get current user session info
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns session info
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string|null $token Share token for public poll sessions
	 * @return DataResponse<Http::STATUS_OK, PollsSession, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/session')]
	public function getSession(?string $token = null): DataResponse {
		return $this->response(fn () => [
			'token' => $token,
			'currentUser' => $this->userSession->getCurrentUser()->jsonSerialize(),
			'appPermissions' => $this->appSettings->getPermissionsArray(),
			'appSettings' => $this->appSettings->getAppSettings(),
		]);
	}
}
