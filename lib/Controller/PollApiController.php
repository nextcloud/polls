<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\Db\Poll;
use OCA\Polls\Service\CommentService;
use OCA\Polls\Service\OptionService;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Service\SubscriptionService;
use OCA\Polls\Service\VoteService;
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
 * @psalm-import-type PollsPoll from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsOption from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsVote from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsComment from \OCA\Polls\ResponseDefinitions
 * @psalm-import-type PollsShare from \OCA\Polls\ResponseDefinitions
 */
#[OpenAPI(scope: 'deprecated')]
class PollApiController extends BaseApiV2OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private CommentService $commentService,
		private PollService $pollService,
		private OptionService $optionService,
		private ShareService $shareService,
		private SubscriptionService $subscriptionService,
		private VoteService $voteService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get list of polls
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns list of polls
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @return DataResponse<Http::STATUS_OK, array{polls: list<PollsPoll>}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/polls')]
	public function listPolls(): DataResponse {
		return $this->response(fn () => ['polls' => array_values(array_map(fn ($p) => $p->jsonSerialize(), $this->pollService->listPolls()))]);
	}

	/**
	 * Get complete poll with all related data
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns complete poll data
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll, options: list<PollsOption>, votes: list<PollsVote>, comments: list<PollsComment>, shares: list<PollsShare>, subscribed: bool}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/poll/{pollId}')]
	public function get(int $pollId): DataResponse {
		return $this->response(fn () => [
			'poll' => $this->pollService->get($pollId)->jsonSerialize(),
			'options' => array_values(array_map(fn ($o) => $o->jsonSerialize(), $this->optionService->list($pollId))),
			'votes' => array_values(array_map(fn ($v) => $v->jsonSerialize(), $this->voteService->list($pollId))),
			'comments' => array_values(array_map(fn ($c) => $c->jsonSerialize(), $this->commentService->list($pollId))),
			'shares' => array_values(array_map(fn ($s) => $s->jsonSerialize(), $this->shareService->list($pollId))),
			'subscribed' => $this->subscriptionService->get($pollId),
		]);
	}

	/**
	 * Add poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 201: Poll created
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $type Poll type ('datePoll', 'textPoll')
	 * @param string $title Poll title
	 * @param string $votingVariant Voting variant
	 * @return DataResponse<Http::STATUS_CREATED, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1.0/poll')]
	public function add(string $type, string $title, string $votingVariant = Poll::VARIANT_SIMPLE): DataResponse {
		return $this->response(fn () => ['poll' => $this->pollService->add($type, $title, votingVariant: $votingVariant)->jsonSerialize()], Http::STATUS_CREATED);
	}

	/**
	 * Update poll configuration
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Poll updated
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @param array<string, mixed> $pollConfiguration Poll configuration
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll, diff: array<string, mixed>, changes: array<string, mixed>}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/{pollId}')]
	public function update(int $pollId, array $pollConfiguration): DataResponse {
		return $this->response(function () use ($pollId, $pollConfiguration): array {
			$result = $this->pollService->update($pollId, $pollConfiguration);
			return [
				'poll' => $result['poll']->jsonSerialize(),
				'diff' => $result['diff'],
				'changes' => $result['changes'],
			];
		});
	}

	/**
	 * Toggle archived status of a poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Archive status toggled
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/{pollId}/archive/toggle')]
	public function toggleArchive(int $pollId): DataResponse {
		return $this->response(fn () => ['poll' => $this->pollService->toggleArchive($pollId)->jsonSerialize()]);
	}

	/**
	 * Close poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Poll closed
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/{pollId}/close')]
	public function close(int $pollId): DataResponse {
		return $this->response(fn () => ['poll' => $this->pollService->close($pollId)->jsonSerialize()]);
	}

	/**
	 * Reopen poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Poll reopened
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/{pollId}/reopen')]
	public function reopen(int $pollId): DataResponse {
		return $this->response(fn () => ['poll' => $this->pollService->reopen($pollId)->jsonSerialize()]);
	}

	/**
	 * Delete poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Poll deleted
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1.0/poll/{pollId}')]
	public function delete(int $pollId): DataResponse {
		return $this->response(fn () => ['poll' => $this->pollService->delete($pollId)->jsonSerialize()]);
	}

	/**
	 * Clone poll
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 201: Poll cloned
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_CREATED, array{poll: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1.0/poll/{pollId}/clone')]
	public function clone(int $pollId): DataResponse {
		return $this->response(function () use ($pollId): array {
			$poll = $this->pollService->clone($pollId);
			$this->optionService->clone($pollId, $poll->getId());
			return ['poll' => $this->pollService->get($poll->getId())->jsonSerialize()];
		}, Http::STATUS_CREATED);
	}

	/**
	 * Transfer all polls from one user to another
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Polls transferred
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param string $sourceUserId User id to transfer polls from
	 * @param string $targetUserId User id to transfer polls to
	 * @return DataResponse<Http::STATUS_OK, array{transferred: list<PollsPoll>}, array{}>
	 */
	#[CORS]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/transfer/{sourceUserId}/{targetUserId}')]
	public function transferPolls(string $sourceUserId, string $targetUserId): DataResponse {
		return $this->response(fn () => ['transferred' => array_values(array_map(fn ($p) => $p->jsonSerialize(), $this->pollService->transferPolls($sourceUserId, $targetUserId)))]);
	}

	/**
	 * Transfer single poll to another user
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Poll transferred
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll to transfer
	 * @param string $targetUserId User id to transfer the poll to
	 * @return DataResponse<Http::STATUS_OK, array{transferred: PollsPoll}, array{}>
	 */
	#[CORS]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1.0/poll/{pollId}/transfer/{targetUserId}')]
	public function transferPoll(int $pollId, string $targetUserId): DataResponse {
		return $this->response(fn () => ['transferred' => $this->pollService->transferPoll($pollId, $targetUserId)->jsonSerialize()]);
	}

	/**
	 * Collect email addresses from participants
	 *
	 * Version 1.0 of the API is deprecated and will be removed in 2027, use version 2 instead.
	 *
	 * 200: Returns participant email addresses
	 * @deprecated 9.4.0 Use version 2 of the API
	 * @param int $pollId Poll id
	 * @return DataResponse<Http::STATUS_OK, array{addresses: list<array{displayName: string, emailAddress: string, combined: string}>}, array{}>
	 */
	#[CORS]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1.0/poll/{pollId}/addresses')]
	public function getParticipantsEmailAddresses(int $pollId): DataResponse {
		return $this->response(fn () => ['addresses' => $this->pollService->getParticipantsEmailAddresses($pollId)]);
	}
}
