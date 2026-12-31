<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Attributes\ShareTokenRequired;
use OCA\Polls\Model\SentResult;
use OCA\Polls\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type PollsShare from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsSentResult from \OCA\Polls\ResponseDefinitions
 */
#[OpenAPI(scope: 'deprecated')]
class ShareApiController extends BaseApiV2OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ShareService $shareService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List shares of a poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns list of shares
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{shares: list<PollsShare>}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/poll/{pollId}/shares')]
	public function list(int $pollId): DataResponse {
		return $this->response(fn () => ['shares' => array_values(array_map(fn ($s) => $s->jsonSerialize(), $this->shareService->list($pollId)))]);
	}

	/**
	 * Get share by token
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns share
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[PublicPage]
	#[NoAdminRequired]
	#[ShareTokenRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/share/{token}')]
	public function get(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->getEffectiveShare($token)->jsonSerialize()]);
	}

	/**
	 * Register as guest for a public poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 201: Guest registered
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @param string $displayName Guest display name
	 * @param string $emailAddress Guest email address
	 * @param string $timeZone Guest time zone
	 * @return DataResponse<Http::STATUS_CREATED, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[ApiRoute(verb: 'POST', url: 'api/v1.0/s/{token}/register')]
	public function register(string $token, string $displayName, string $emailAddress = '', string $timeZone = ''): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->registerGuest($token, $displayName, $emailAddress, $timeZone)->jsonSerialize(),
		], Http::STATUS_CREATED);
	}

	/**
	 * Set email address for a share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Email address updated
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @param string $emailAddress New email address
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: 'api/v1.0/s/{token}/email/{emailAddress}')]
	public function setEmailAddress(string $token, string $emailAddress = ''): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->setEmailAddress($this->shareService->getEffectiveShare($token), $emailAddress)->jsonSerialize(),
		]);
	}

	/**
	 * Delete email address from share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Email address removed
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: 'api/v1.0/s/{token}/email')]
	public function deleteEmailAddress(string $token): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->deleteEmailAddress($this->shareService->getEffectiveShare($token))->jsonSerialize(),
		]);
	}

	/**
	 * Add share to a poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 201: Share added
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @param string $type Share type
	 * @param string $userId User id
	 * @param string $displayName Display name of user
	 * @param string $emailAddress Email address of user
	 * @return DataResponse<Http::STATUS_CREATED, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1.0/poll/{pollId}/share/{type}')]
	public function add(int $pollId, string $type, string $userId = '', string $displayName = '', string $emailAddress = ''): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->add($pollId, $type, $userId, $displayName, $emailAddress)->jsonSerialize()], Http::STATUS_CREATED);
	}

	/**
	 * Delete share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Share deleted
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1.0/share/{token}')]
	public function delete(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->deleteByToken($token)->jsonSerialize()]);
	}

	/**
	 * Restore deleted share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Share restored
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/share/{token}/restore')]
	public function restore(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->deleteByToken($token, restore: true)->jsonSerialize()]);
	}

	/**
	 * Lock a share (read only)
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Share locked
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/share/{token}/lock')]
	public function lock(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->lockByToken($token)->jsonSerialize()]);
	}

	/**
	 * Unlock share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Share unlocked
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/share/{token}/unlock')]
	public function unlock(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->lockByToken($token, unlock: true)->jsonSerialize()]);
	}

	/**
	 * Send invitation mails for a share
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Invitation sent
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare, sentResult: PollsSentResult}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/share/{token}/invite')]
	public function sendInvitation(string $token): DataResponse {
		return $this->response(function () use ($token): array {
			$share = $this->shareService->get($token);
			$sentResult = new SentResult();
			return [
				'share' => $share->jsonSerialize(),
				'sentResult' => $this->shareService->sendInvitation($share, $sentResult)->jsonSerialize(),
			];
		});
	}
}
