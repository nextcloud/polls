<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Controller\PublicController;
use OCA\Polls\Controller\VoteController;
use OCA\Polls\Db\Option;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\Vote;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Event\VotesDeletedEvent;
use OCA\Polls\Event\VoteSetEvent;
use OCA\Polls\Model\SimpleOption;
use OCA\Polls\Service\OptionService;
use OCA\Polls\Service\VoteService;
use OCA\Polls\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCA\Polls\Tests\Unit\RecordsEvents;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\AppFramework\Http;
use OCP\ISession;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

class VoteServiceTest extends UnitTestCase {
	use RecordsAuditEvents;
	use RecordsEvents;

	private VoteService $voteService;
	private OptionService $optionService;
	private PollMapper $pollMapper;
	private ShareMapper $shareMapper;
	private VoteMapper $voteMapper;
	private ISession $session;
	private UserSession $userSession;

	private Poll $poll;
	private Option $option;
	private Share $ownerShare;
	private Share $externalShare;

	private const EXTERNAL_USER_ID = 'ext_voter_test';

	protected function setUp(): void {
		parent::setUp();
		$this->session = Server::get(ISession::class);
		$this->pollMapper = Server::get(PollMapper::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->voteMapper = Server::get(VoteMapper::class);
		$this->voteService = Server::get(VoteService::class);
		$this->optionService = Server::get(OptionService::class);
		$this->userSession = Server::get(UserSession::class);

		// Poll owned by admin, private access, voting open (useNo=0 is default)
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setAccess(Poll::ACCESS_PRIVATE);
		$poll->setExpire(0);
		$poll->setUseNo(0);
		$this->poll = $this->pollMapper->insert($poll);

		// TYPE_USER share for admin — gives getCurrentUser() a User object (TYPE_USER)
		$ownerShare = $this->fm->instance('OCA\Polls\Db\Share');
		$ownerShare->setPollId($this->poll->getId());
		$ownerShare->setType(Share::TYPE_USER);
		$ownerShare->setUserId('admin');
		$this->ownerShare = $this->shareMapper->insert($ownerShare);

		// TYPE_EXTERNAL share for a simulated external participant
		$externalShare = $this->fm->instance('OCA\Polls\Db\Share');
		$externalShare->setPollId($this->poll->getId());
		$externalShare->setType(Share::TYPE_EXTERNAL);
		$externalShare->setUserId(self::EXTERNAL_USER_ID);
		$this->externalShare = $this->shareMapper->insert($externalShare);

		// Login before creating option so OptionService can check permissions
		$this->loginAsOwner();

		// Option created via service so pollOptionHash is computed and stored in DB
		// (factory-created options bypass setPoll() and lack the hash, causing VoteMapper
		// join failures)
		$this->option = $this->optionService->add(
			$this->poll->getId(),
			(new SimpleOption())->setText('Test option')
		);
	}

	protected function tearDown(): void {
		parent::tearDown();
		$this->voteMapper->deleteByPollAndUserId($this->poll->getId(), 'admin');
		$this->voteMapper->deleteByPollAndUserId($this->poll->getId(), self::EXTERNAL_USER_ID);
		$this->shareMapper->delete($this->ownerShare);
		$this->shareMapper->delete($this->externalShare);
		$this->pollMapper->delete($this->poll);
	}

	// --- session helpers ---

	/**
	 * Login as poll owner via TYPE_USER share.
	 * UserSession resolves getCurrentUser() → User('admin') with TYPE_USER.
	 */
	private function loginAsOwner(): void {
		$this->userSession->cleanSession();
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));
		$this->session->set(UserSession::SESSION_KEY_SHARE_TOKEN, $this->ownerShare->getToken());
	}

	/**
	 * Login as external participant via TYPE_EXTERNAL share.
	 * Clear the NC user session first so isLoggedIn() returns false and
	 * UserSession resolves getCurrentUser() via share token → GenericUser(TYPE_EXTERNAL).
	 */
	private function loginAsExternalUser(): void {
		$this->userSession->cleanSession();
		Server::get(IUserSession::class)->setUser(null);
		$this->session->set(UserSession::SESSION_KEY_SHARE_TOKEN, $this->externalShare->getToken());
	}

	// --- set vote ---

	public function testOwnerCanSetVoteYes(): void {
		$vote = $this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$this->assertInstanceOf(Vote::class, $vote);
		$this->assertSame(Vote::VOTE_YES, $vote->getVoteAnswer());
		$this->assertSame('admin', $vote->getUserId());
		$this->assertSame($this->poll->getId(), $vote->getPollId());
	}

	public function testOwnerCanSetVoteMaybe(): void {
		$vote = $this->voteService->set($this->option->getId(), Vote::VOTE_EVENTUALLY);
		$this->assertSame(Vote::VOTE_EVENTUALLY, $vote->getVoteAnswer());
	}

	public function testOwnerCanUpdateVoteFromYesToMaybe(): void {
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$updated = $this->voteService->set($this->option->getId(), Vote::VOTE_EVENTUALLY);
		$this->assertSame(Vote::VOTE_EVENTUALLY, $updated->getVoteAnswer());
	}

	public function testSetSameAnswerIsIdempotent(): void {
		$first = $this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$second = $this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		// Returns existing vote without change
		$this->assertSame($first->getId(), $second->getId());
		$this->assertSame(Vote::VOTE_YES, $second->getVoteAnswer());
	}

	public function testSetVoteNoDeletesExistingVoteWhenUseNoIsFalse(): void {
		// useNo=0 (default): setting 'no' on an existing vote deletes it
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$result = $this->voteService->set($this->option->getId(), Vote::VOTE_NO);
		// Service returns null after deletion
		$this->assertNull($result);
	}

	// --- limits ---

	/**
	 * The option is booked out by another participant
	 */
	public function testOptionLimitIsReportedInPublicPolls(): void {
		$this->poll->setOptionLimit(1);
		$this->pollMapper->update($this->poll);
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);

		$this->loginAsExternalUser();
		$response = Server::get(PublicController::class)->setVote($this->option->getId(), Vote::VOTE_YES);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'Option limit exceeded', 'reason' => 'optionLimit'], $response->getData());
	}

	/**
	 * The participant used all votes for other options
	 */
	public function testVoteLimitIsReported(): void {
		$this->poll->setVoteLimit(1);
		$this->pollMapper->update($this->poll);
		$secondOption = $this->optionService->add($this->poll->getId(), (new SimpleOption())->setText('Second option'));
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);

		$response = Server::get(VoteController::class)->set($secondOption->getId(), Vote::VOTE_YES);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'Vote limit exceeded', 'reason' => 'voteLimit'], $response->getData());
	}

	public function testSetVoteNoStoredWhenUseNoIsTrue(): void {
		// Enable 'no' votes on the poll
		$this->poll->setUseNo(1);
		$this->pollMapper->update($this->poll);

		$vote = $this->voteService->set($this->option->getId(), Vote::VOTE_NO);
		$this->assertSame(Vote::VOTE_NO, $vote->getVoteAnswer());

		// Restore default
		$this->poll->setUseNo(0);
		$this->pollMapper->update($this->poll);
	}

	// --- external user ---

	public function testExternalUserCanVote(): void {
		$this->loginAsExternalUser();
		$vote = $this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$this->assertInstanceOf(Vote::class, $vote);
		$this->assertSame(Vote::VOTE_YES, $vote->getVoteAnswer());
		$this->assertSame(self::EXTERNAL_USER_ID, $vote->getUserId());
	}

	// --- list ---

	public function testOwnerCanListAllVotes(): void {
		// Create votes for both owner and external user
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$this->loginAsExternalUser();
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);

		// Switch back to owner and list
		$this->loginAsOwner();
		$votes = $this->voteService->list($this->poll->getId());
		$this->assertCount(2, $votes);
	}

	// --- deleteUserFromPoll ---

	/**
	 * @return array{array<string, mixed>[], array<string, mixed>[]} Votes with users and the votes with assigned voters
	 */
	private function getBothLists(): array {
		$votes = json_decode(json_encode($this->voteService->list($this->poll->getId())), true);
		$result = json_decode(json_encode($this->voteService->listWithVoters($this->poll->getId())), true);
		$userIds = array_column($result['voters'], 'id');
		$this->assertCount(2, $result['voters']);
		$this->assertSame(array_unique($userIds), $userIds);

		$assigned = array_map(static function (array $vote) use ($result): array {
			$vote['user'] = $result['voters'][$vote['voter']];
			unset($vote['voter']);
			return $vote;
		}, $result['votes']);

		return [$votes, $assigned];
	}

	private function addVotesOfTwoUsers(): void {
		$secondOption = $this->optionService->add($this->poll->getId(), (new SimpleOption())->setText('Second option'));
		foreach ([$this->option, $secondOption] as $option) {
			$this->loginAsOwner();
			$this->voteService->set($option->getId(), Vote::VOTE_YES);
			$this->loginAsExternalUser();
			$this->voteService->set($option->getId(), Vote::VOTE_EVENTUALLY);
		}
	}

	public function testVotersAreListedOnce(): void {
		$this->addVotesOfTwoUsers();

		foreach ([$this->loginAsOwner(...), $this->loginAsExternalUser(...)] as $login) {
			$login();
			[$votes, $assigned] = $this->getBothLists();
			$this->assertCount(4, $votes);
			$this->assertEquals($votes, $assigned);
		}
	}

	public function testVotersStayAnonymous(): void {
		$this->addVotesOfTwoUsers();
		$this->poll->setAnonymous(-1);
		$this->poll = $this->pollMapper->update($this->poll);

		$this->loginAsOwner();
		[$votes, $assigned] = $this->getBothLists();
		$this->assertEquals($votes, $assigned);
		$this->assertStringNotContainsString(
			self::EXTERNAL_USER_ID,
			json_encode($this->voteService->listWithVoters($this->poll->getId())),
		);
	}

	public function testOwnerCanDeleteOwnVotesFromPoll(): void {
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$userId = null;
		$events = $this->recordAuditEvents(function () use (&$userId): void {
			$userId = $this->voteService->deleteUserFromPoll($this->poll->getId());
		});
		$this->assertSame('admin', $userId);
		$this->assertSame([], $events);

		$remainingVotes = $this->voteMapper->findByPollAndUser($this->poll->getId(), 'admin');
		$this->assertEmpty($remainingVotes);
	}

	public function testDeletingVotesDispatchesVotesDeletedEvent(): void {
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$delete = fn () => $this->voteService->deleteUserFromPoll($this->poll->getId());

		$events = $this->recordEvents(VotesDeletedEvent::class, $delete);
		$this->assertCount(1, $events);
		$this->assertSame($this->poll->getId(), $events[0]->getPollId());

		$this->assertCount(0, $this->recordEvents(VoteSetEvent::class, $delete));
	}

	public function testOwnerDeletingOrphanedVotesOfOthersLogsNoAuditEvent(): void {
		$this->loginAsExternalUser();
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);

		$this->loginAsOwner();
		$this->optionService->delete($this->option->getId());
		$events = $this->recordAuditEvents(
			fn () => $this->voteService->deleteUserFromPoll($this->poll->getId(), self::EXTERNAL_USER_ID, deleteOnlyOrphaned: true)
		);

		$this->assertSame([], $events);
	}

	public function testDeletingOrphanedVotesDispatchesEventOnlyIfVotesWereDeleted(): void {
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);
		$delete = fn () => $this->voteService->deleteUserFromPoll($this->poll->getId(), deleteOnlyOrphaned: true);

		$this->assertCount(0, $this->recordEvents(VotesDeletedEvent::class, $delete));

		$this->optionService->delete($this->option->getId());
		$this->assertCount(1, $this->recordEvents(VotesDeletedEvent::class, $delete));
	}

	public function testOwnerCanDeleteExternalUserVotesFromPoll(): void {
		$this->loginAsExternalUser();
		$this->voteService->set($this->option->getId(), Vote::VOTE_YES);

		// Owner deletes the external user's votes
		$this->loginAsOwner();
		$userId = null;
		$events = $this->recordAuditEvents(function () use (&$userId): void {
			$userId = $this->voteService->deleteUserFromPoll($this->poll->getId(), self::EXTERNAL_USER_ID);
		});
		$this->assertSame(self::EXTERNAL_USER_ID, $userId);
		$this->assertAuditEvent($events, 'polls.votes.deleted', 'Votes of user %s were deleted from poll %s by %s', ['userId' => self::EXTERNAL_USER_ID, 'pollId' => $this->poll->getId(), 'actor' => 'admin']);

		$remainingVotes = $this->voteMapper->findByPollAndUser($this->poll->getId(), self::EXTERNAL_USER_ID);
		$this->assertEmpty($remainingVotes);
	}
}
