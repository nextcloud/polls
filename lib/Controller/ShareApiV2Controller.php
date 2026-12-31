<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Attributes\ShareTokenRequired;
use OCA\Polls\Db\Poll;
use OCA\Polls\Model\SentResult;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type PollsShare from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsSentResult from \OCA\Polls\ResponseDefinitions
 */
class ShareApiV2Controller extends ApiV2BaseOCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private PollService $pollService,
		private ShareService $shareService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List shares of a poll
	 * 200: Returns list of shares
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{shares: list<PollsShare>}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v2/poll/{pollId}/shares')]
	public function list(int $pollId): DataResponse {
		return $this->response(function () use ($pollId): array {
			// The service returns an empty list, if the poll must not be edited
			$this->pollService->get($pollId)->request(Poll::PERMISSION_POLL_EDIT);
			return ['shares' => $this->serializeList($this->shareService->list($pollId))];
		});
	}

	/**
	 * Get share by token
	 * 200: Returns share
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[PublicPage]
	#[NoAdminRequired]
	#[ShareTokenRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v2/share/{token}')]
	public function get(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->getEffectiveShare($token)->jsonSerialize()]);
	}

	/**
	 * Register as external participant of a public poll
	 * 201: Participant registered
	 * @param string $token Share token
	 * @param string $displayName Display name of the participant
	 * @param string $emailAddress Email address of the participant
	 * @param string $timeZone Time zone of the participant
	 * @return DataResponse<Http::STATUS_CREATED, array{share: PollsShare}, array{}>
	 * @throws OCSBadRequestException Invalid input
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/v2/s/{token}/register')]
	public function register(string $token, string $displayName, string $emailAddress = '', string $timeZone = ''): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->registerGuest($token, $displayName, $emailAddress, $timeZone)->jsonSerialize(),
		], Http::STATUS_CREATED);
	}

	/**
	 * Set email address for a share
	 * 200: Email address updated
	 * @param string $token Share token
	 * @param string $emailAddress New email address
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSBadRequestException Invalid input
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/s/{token}/email')]
	public function setEmailAddress(string $token, string $emailAddress): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->setEmailAddress($this->shareService->getEffectiveShare($token), $emailAddress)->jsonSerialize(),
		]);
	}

	/**
	 * Delete email address from share
	 * 200: Email address removed
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSBadRequestException Invalid input
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[PublicPage]
	#[ShareTokenRequired]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v2/s/{token}/email')]
	public function deleteEmailAddress(string $token): DataResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->deleteEmailAddress($this->shareService->getEffectiveShare($token))->jsonSerialize(),
		]);
	}

	/**
	 * Add share to a poll
	 * 201: Share added
	 * @param int $pollId Poll id
	 * @param string $type Share type
	 * @param string $userId User id
	 * @param string $displayName Display name of user
	 * @param string $emailAddress Email address of user
	 * @return DataResponse<Http::STATUS_CREATED, array{share: PollsShare}, array{}>
	 * @throws OCSBadRequestException Invalid input
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v2/poll/{pollId}/share/{type}')]
	public function add(int $pollId, string $type, string $userId = '', string $displayName = '', string $emailAddress = ''): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->add($pollId, $type, $userId, $displayName, $emailAddress)->jsonSerialize()], Http::STATUS_CREATED);
	}

	/**
	 * Delete share
	 * 200: Share deleted
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v2/share/{token}')]
	public function delete(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->deleteByToken($token)->jsonSerialize()]);
	}

	/**
	 * Restore deleted share
	 * 200: Share restored
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/share/{token}/restore')]
	public function restore(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->deleteByToken($token, restore: true)->jsonSerialize()]);
	}

	/**
	 * Lock a share (read only)
	 * 200: Share locked
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/share/{token}/lock')]
	public function lock(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->lockByToken($token)->jsonSerialize()]);
	}

	/**
	 * Unlock share
	 * 200: Share unlocked
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/share/{token}/unlock')]
	public function unlock(string $token): DataResponse {
		return $this->response(fn () => ['share' => $this->shareService->lockByToken($token, unlock: true)->jsonSerialize()]);
	}

	/**
	 * Send invitation mails for a share
	 * 200: Invitation sent
	 * @param string $token Share token
	 * @return DataResponse<Http::STATUS_OK, array{share: PollsShare, sentResult: PollsSentResult}, array{}>
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/share/{token}/invite')]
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
