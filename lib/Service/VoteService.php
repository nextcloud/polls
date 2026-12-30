<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Service;

use OCA\Polls\Db\Option;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Db\Vote;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Event\VotesDeletedEvent;
use OCA\Polls\Event\VoteSetEvent;
use OCA\Polls\Exceptions\ForbiddenException;
use OCA\Polls\Exceptions\NotFoundException;
use OCA\Polls\Exceptions\VoteLimitExceededException;
use OCA\Polls\UserSession;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;

class VoteService {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IEventDispatcher $eventDispatcher,
		private OptionMapper $optionMapper,
		private PollMapper $pollMapper,
		private UserMapper $userMapper,
		private Vote $vote,
		private VoteMapper $voteMapper,
		private UserSession $userSession,
	) {
	}

	/**
	 * Read all votes of a poll based on the poll id and return list as array
	 *
	 * @return Vote[]
	 */
	public function list(int $pollId): array {
		$poll = $this->pollMapper->get($pollId)
			->request(Poll::PERMISSION_POLL_ACCESS);

		try {
			$poll->request(Poll::PERMISSION_POLL_RESULTS_VIEW);
			$votes = $this->voteMapper->findByPoll($pollId);
			$userIds = array_unique(array_map(static fn (Vote $vote): string => $vote->getUserId(), $votes));
			$this->userMapper->preloadParticipantShares($pollId, $userIds);
		} catch (ForbiddenException $e) {
			// Just return the participants votes, no further anoymizing or obfuscating is nessecary
			$votes = $this->voteMapper->findByPollAndUser($pollId, ($this->userSession->getCurrentUserId()));
		}

		return $votes;
	}

	/**
	 * Read all votes of a poll for the frontend
	 *
	 * Every voter is included only once, because repeating the user for every single vote
	 * results in huge responses. `voter` is the position in the list of voters.
	 * The user id must not be used as reference, it could be a hidden one of an anonymous poll.
	 *
	 * @return array{votes: list<array>, voters: list<array>}
	 */
	public function listWithVoters(int $pollId): array {
		$votes = [];
		$voters = [];
		$positions = [];

		foreach ($this->list($pollId) as $vote) {
			$userId = $vote->getUserId();

			if (!isset($positions[$userId])) {
				$positions[$userId] = count($voters);
				$voters[] = $vote->getUser()->jsonSerialize();
			}

			$votes[] = [...$vote->getArrayWithoutUser(), 'voter' => $positions[$userId]];
		}

		return ['votes' => $votes, 'voters' => $voters];
	}

	private function checkVoteLimit(Option $option): void {
		// check, if the optionlimit is reached or exceeded, if one is set
		if ($option->getIsLockedByOptionLimit()) {
			throw new VoteLimitExceededException(VoteLimitExceededException::REASON_OPTION_LIMIT);
		}

		if ($option->getIsLockedByVotesLimit()) {
			throw new VoteLimitExceededException(VoteLimitExceededException::REASON_VOTE_LIMIT);
		}
	}

	/**
	 * Set vote
	 */
	public function set(Option|int $optionOrOptionId, string $setTo): ?Vote {
		if ($optionOrOptionId instanceof Option) {
			$option = $optionOrOptionId;
		} else {
			$option = $this->optionMapper->find($optionOrOptionId);
		}
		$poll = $this->pollMapper->get($option->getPollId())
			->request(Poll::PERMISSION_VOTE_EDIT);

		if ($option->getIsLocked()) {
			$this->checkVoteLimit($option);
			throw new NotFoundException();
		}

		try {
			$this->vote = $this->voteMapper->findSingleVote($poll->getId(), $option->getPollOptionText(), $this->userSession->getCurrentUserId());

			if ($setTo === $this->vote->getVoteAnswer()) {
				return $this->vote;
			}

			if ($setTo === Vote::VOTE_YES) {
				$this->checkVoteLimit($option);
			}

			//  delete no votes, if poll setting is set to useNo === 0
			$deleteVoteInsteadOfNoVote = in_array(trim($setTo), [Vote::VOTE_NO, '']) && !boolval($poll->getUseNo());

			if ($deleteVoteInsteadOfNoVote) {
				$this->voteMapper->delete($this->vote);
				$this->eventDispatcher->dispatchTyped(new VoteSetEvent($this->vote));
				return null;
			} else {
				$this->vote->setVoteAnswer($setTo);
				$this->vote = $this->voteMapper->update($this->vote);
			}
		} catch (DoesNotExistException $e) {
			// Vote does not exist, insert as new Vote
			$this->vote = $option->getNewVote($this->userSession->getCurrentUserId());

			$this->vote->setVoteAnswer($setTo);
			$this->vote = $this->voteMapper->insert($this->vote);
		}

		$this->eventDispatcher->dispatchTyped(new VoteSetEvent($this->vote));
		return $this->vote;
	}

	/**
	 * Remove user from poll
	 *
	 * @param int $pollId poll id of the poll the votes get deleted from
	 * @param string $userId user id of the user, the votes get deleted from
	 * @param bool $deleteOnlyOrphaned - false deletes all votes of the specified user, true only the orphaned votes aka votes without an option
	 */
	public function deleteUserFromPoll(int $pollId, string $userId = '', bool $deleteOnlyOrphaned = false): string {
		if ($userId === '') {
			// if no user set, use current user
			$userId = $this->userSession->getCurrentUserId();
		}

		// Set default right to delete all votes of the user
		$checkRight = Poll::PERMISSION_VOTE_FOREIGN_CHANGE;
		if ($userId === $this->userSession->getCurrentUserId()) {
			// allow current user to remove his own votes
			$checkRight = Poll::PERMISSION_VOTE_EDIT;
		}

		$this->pollMapper->get($pollId)->request($checkRight);

		return $this->delete($pollId, $userId, $deleteOnlyOrphaned);
	}

	/**
	 * Remove user from poll
	 * @param int $pollId poll id of the poll the votes get deleted from
	 * @param string $userId user id of the user, the votes get deleted from. No user affects the current user
	 * @param bool $deleteOnlyOrphaned - false deletes all votes of the specified user, true only the orphaned votes aka votes without an option
	 */
	private function delete(int $pollId, string $userId, bool $deleteOnlyOrphaned = false): string {
		if ($deleteOnlyOrphaned) {
			$votes = $this->voteMapper->findOrphanedByPollandUser($pollId, $userId);
			foreach ($votes as $vote) {
				$this->voteMapper->delete($vote);
			}
			if (count($votes) > 0) {
				$this->eventDispatcher->dispatchTyped(new VotesDeletedEvent($pollId, $userId, orphanedOnly: true));
			}
			return $userId;
		}

		$this->voteMapper->deleteByPollAndUserId($pollId, $userId);
		$this->eventDispatcher->dispatchTyped(new VotesDeletedEvent($pollId, $userId));
		return $userId;
	}
}
