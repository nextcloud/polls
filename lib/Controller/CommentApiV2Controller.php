<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\Service\CommentService;
use OCA\Polls\Service\PollService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\CORS;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;

/**
 * @psalm-api
 * @psalm-import-type PollsComment from \OCA\Polls\ResponseDefinitions
 */
class CommentApiV2Controller extends ApiV2BaseOCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private CommentService $commentService,
		private PollService $pollService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get all comments of a poll
	 * 200: Returns list of comments
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{comments: list<PollsComment>}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v2/poll/{pollId}/comments')]
	public function list(int $pollId): DataResponse {
		return $this->response(function () use ($pollId): array {
			// The service returns an empty list, if the poll is not accessible
			$this->pollService->get($pollId);
			return ['comments' => $this->serializeList($this->commentService->list($pollId))];
		});
	}

	/**
	 * Add comment
	 * 201: Comment added
	 * @param int $pollId Poll id
	 * @param string $comment Comment text to add
	 * @param bool $confidential Whether the comment is only visible to the poll owner and the author
	 * @return DataResponse<Http::STATUS_CREATED, array{comment: PollsComment}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v2/poll/{pollId}/comment')]
	public function add(int $pollId, string $comment, bool $confidential = false): DataResponse {
		return $this->response(fn () => ['comment' => $this->commentService->add($comment, $pollId, $confidential)->jsonSerialize()], Http::STATUS_CREATED);
	}

	/**
	 * Delete comment
	 * 200: Comment deleted
	 * @param int $commentId Id of comment to delete
	 * @return DataResponse<Http::STATUS_OK, array{comment: PollsComment}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v2/comment/{commentId}')]
	public function delete(int $commentId): DataResponse {
		return $this->response(fn () => ['comment' => $this->commentService->delete($commentId)->jsonSerialize()]);
	}

	/**
	 * Restore comment
	 * 200: Comment restored
	 * @param int $commentId Id of comment to restore
	 * @return DataResponse<Http::STATUS_OK, array{comment: PollsComment}, array{}>
	 * @throws OCSForbiddenException Not allowed for the current user
	 * @throws OCSNotFoundException Not found
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v2/comment/{commentId}/restore')]
	public function restore(int $commentId): DataResponse {
		return $this->response(fn () => ['comment' => $this->commentService->restore($commentId)->jsonSerialize()]);
	}
}
