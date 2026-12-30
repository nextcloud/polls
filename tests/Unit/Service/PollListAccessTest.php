<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\Option;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollGroup;
use OCA\Polls\Db\PollGroupMapper;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\VoteService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\IGroupManager;
use OCP\ISession;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Search\ISearchQuery;
use OCP\Server;

/**
 * The poll list is preselected by the database. Every way to get access to a poll
 * has to be covered by this selection.
 */
class PollListAccessTest extends UnitTestCase {
	private const READER = 'polllistreader';
	private const GROUP = 'polllistgroup';
	private const FOREIGN_GROUP = 'polllistforeign';
	private const TITLE = 'polllistaccess';

	private PollMapper $pollMapper;
	private ShareMapper $shareMapper;
	private PollGroupMapper $pollGroupMapper;
	/** @var Poll[] */
	private array $polls = [];
	/** @var PollGroup[] */
	private array $pollGroups = [];
	/** @var Share[] */
	private array $shares = [];

	protected function setUp(): void {
		parent::setUp();
		$userManager = Server::get(IUserManager::class);
		$groupManager = Server::get(IGroupManager::class);
		$reader = $userManager->get(self::READER) ?? $userManager->createUser(self::READER, 'Kq7!vexing-Tapir-41');
		$groupManager->createGroup(self::GROUP)->addUser($reader);
		$groupManager->createGroup(self::FOREIGN_GROUP);

		Server::get(IUserSession::class)->setUser($reader);
		Server::get(UserSession::class)->cleanSession();

		$this->pollMapper = Server::get(PollMapper::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->pollGroupMapper = Server::get(PollGroupMapper::class);
	}

	protected function tearDown(): void {
		foreach ($this->shares as $share) {
			$this->shareMapper->delete($share);
		}
		foreach ($this->polls as $poll) {
			foreach ($this->pollGroups as $pollGroup) {
				$this->pollGroupMapper->removePollFromGroup($poll->getId(), $pollGroup->getId());
			}
			$this->pollMapper->delete($poll);
		}
		foreach ($this->pollGroups as $pollGroup) {
			$this->pollGroupMapper->delete($pollGroup);
		}
		Server::get(UserSession::class)->cleanSession();
		Server::get(IUserManager::class)->get(self::READER)?->delete();
		Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
		Server::get(IGroupManager::class)->get(self::FOREIGN_GROUP)?->delete();
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));
		parent::tearDown();
	}

	private function addPoll(string $owner = 'admin', string $access = Poll::ACCESS_PRIVATE, int $deleted = 0): Poll {
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setTitle(self::TITLE);
		$poll->setOwner($owner);
		$poll->setAccess($access);
		$poll->setDeleted($deleted);
		return $this->polls[] = $this->pollMapper->insert($poll);
	}

	private function addShare(int $pollId, string $type, string $userId, int $deleted = 0, int $locked = 0, int $groupId = 0): Share {
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($pollId);
		$share->setGroupId($groupId);
		$share->setType($type);
		$share->setUserId($userId);
		$share->setDeleted($deleted);
		$share->setLocked($locked);
		return $this->shares[] = $this->shareMapper->insert($share);
	}

	private function addPollGroup(int $pollId): PollGroup {
		$pollGroup = $this->fm->instance('OCA\Polls\Db\PollGroup');
		$pollGroup->setOwner('admin');
		$pollGroup = $this->pollGroupMapper->insert($pollGroup);
		$this->pollGroupMapper->addPollToGroup($pollId, $pollGroup->getId());
		return $this->pollGroups[] = $pollGroup;
	}

	private function addOption(int $pollId, string $text): Option {
		$option = $this->fm->instance('OCA\Polls\Db\Option');
		$option->setPoll($pollId);
		$option->setText($text);
		return Server::get(OptionMapper::class)->insert($option);
	}

	private function addVote(int $pollId, string $optionText, string $userId, string $answer): void {
		$vote = $this->fm->instance('OCA\Polls\Db\Vote');
		$vote->setPollId($pollId);
		$vote->setUserId($userId);
		$vote->setVoteOptionText($optionText);
		$vote->setVoteAnswer($answer);
		Server::get(VoteMapper::class)->insert($vote);
	}

	/**
	 * @param Poll[] $polls
	 * @return int[]
	 */
	private function getOwnIds(array $polls): array {
		$ids = array_intersect(
			array_map(static fn (Poll $poll): int => $poll->getId(), $polls),
			array_map(static fn (Poll $poll): int => $poll->getId(), $this->polls),
		);
		sort($ids);
		return $ids;
	}

	/**
	 * @param Poll[] $expected
	 */
	private function assertListed(array $expected): void {
		$pollService = Server::get(PollService::class);
		$expectedIds = array_map(static fn (Poll $poll): int => $poll->getId(), $expected);
		sort($expectedIds);

		$this->assertSame($expectedIds, $this->getOwnIds($pollService->listPolls()));

		// The preselection must not hide any poll, which passes the permission check
		$allowed = array_filter(
			$this->pollMapper->findForMe(self::READER),
			static fn (Poll $poll): bool => $poll->getIsAllowed(Poll::PERMISSION_POLL_ACCESS),
		);
		$this->assertSame($this->getOwnIds($allowed), $expectedIds);

		// Archived polls are not part of the search
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn(self::TITLE);
		$active = array_filter($expected, static fn (Poll $poll): bool => !$poll->getDeleted());
		$this->assertCount(count($active), $this->getOwnIds($pollService->search($query)));
	}

	public function testOwnPolls(): void {
		$this->addPoll();
		$own = $this->addPoll(self::READER);
		$archived = $this->addPoll(self::READER, deleted: 1);
		$this->assertListed([$own, $archived]);
	}

	public function testOpenPolls(): void {
		$open = $this->addPoll(access: Poll::ACCESS_OPEN);
		$this->addPoll(access: Poll::ACCESS_OPEN, deleted: 1);
		$this->assertListed([$open]);
	}

	public function testPersonalShares(): void {
		$user = $this->addPoll();
		$this->addShare($user->getId(), Share::TYPE_USER, self::READER);
		$admin = $this->addPoll();
		$this->addShare($admin->getId(), Share::TYPE_ADMIN, self::READER);
		$locked = $this->addPoll();
		$this->addShare($locked->getId(), Share::TYPE_USER, self::READER, locked: 1);
		$deleted = $this->addPoll();
		$this->addShare($deleted->getId(), Share::TYPE_USER, self::READER, deleted: 1);
		$foreign = $this->addPoll();
		$this->addShare($foreign->getId(), Share::TYPE_USER, 'admin');
		$this->assertListed([$user, $admin, $locked]);
	}

	public function testGroupShares(): void {
		$member = $this->addPoll();
		$this->addShare($member->getId(), Share::TYPE_GROUP, self::GROUP);
		$deleted = $this->addPoll();
		$this->addShare($deleted->getId(), Share::TYPE_GROUP, self::GROUP, deleted: 1);
		$foreign = $this->addPoll();
		$this->addShare($foreign->getId(), Share::TYPE_GROUP, self::FOREIGN_GROUP);
		$this->assertListed([$member]);
	}

	/**
	 * A user share for an id, which is also the id of one of the user's groups
	 */
	public function testUserShareNamedLikeGroup(): void {
		$poll = $this->addPoll();
		$this->addShare($poll->getId(), Share::TYPE_USER, self::GROUP);
		$this->assertListed([]);
	}

	public function testPollGroupShares(): void {
		$shared = $this->addPoll();
		$this->addShare(0, Share::TYPE_USER, self::READER, groupId: $this->addPollGroup($shared->getId())->getId());
		$deleted = $this->addPoll();
		$this->addShare(0, Share::TYPE_USER, self::READER, deleted: 1, groupId: $this->addPollGroup($deleted->getId())->getId());
		$notShared = $this->addPoll();
		$this->addPollGroup($notShared->getId());
		$this->assertListed([$shared]);
	}

	public function testParticipatedPolls(): void {
		$voted = $this->addPoll();
		$this->addOption($voted->getId(), 'A');
		$this->addVote($voted->getId(), 'A', self::READER, 'no');
		$foreign = $this->addPoll();
		$this->addOption($foreign->getId(), 'A');
		$this->addVote($foreign->getId(), 'A', 'admin', 'yes');
		$this->assertListed([$voted]);
	}

	public function testAccessViaShareToken(): void {
		$poll = $this->addPoll();
		$share = $this->addShare($poll->getId(), Share::TYPE_PUBLIC, 'publicuser');
		$this->addPoll();
		Server::get(ISession::class)->set(UserSession::SESSION_KEY_SHARE_TOKEN, $share->getToken());
		$this->assertListed([$poll]);
	}

	/**
	 * Several own yes votes must not influence the counters of the options
	 */
	public function testOptionCounters(): void {
		$poll = $this->addPoll(self::READER);
		foreach (['A', 'B', 'C'] as $text) {
			$this->addOption($poll->getId(), $text);
			$this->addVote($poll->getId(), $text, self::READER, $text === 'C' ? 'maybe' : 'yes');
			$this->addVote($poll->getId(), $text, 'voter1', 'yes');
			$this->addVote($poll->getId(), $text, 'voter2', 'no');
		}

		$counters = [];
		foreach (Server::get(OptionMapper::class)->findByPoll($poll->getId()) as $option) {
			$counters[$option->getPollOptionText()] = [
				$option->getVotesYes(),
				$option->getVotesMaybe(),
				$option->getVotesNo(),
				$option->getCountOptionVotes(),
				$option->getUserVoteAnswer(),
				$option->getUserCountYesVotes(),
			];
		}
		ksort($counters);
		$this->assertSame([
			'A' => [2, 0, 1, 3, 'yes', 2],
			'B' => [2, 0, 1, 3, 'yes', 2],
			'C' => [1, 1, 1, 3, 'maybe', 2],
		], $counters);
	}

	/**
	 * The users of all votes are resolved by their shares
	 */
	public function testVotersAreResolved(): void {
		$poll = $this->addPoll(self::READER);
		$this->addOption($poll->getId(), 'A');
		$share = $this->addShare($poll->getId(), Share::TYPE_EXTERNAL, 'externalvoter');
		$this->addShare($poll->getId(), Share::TYPE_ADMIN, 'admin');
		foreach ([self::READER, 'externalvoter', 'admin', 'unknownvoter'] as $userId) {
			$this->addVote($poll->getId(), 'A', $userId, 'yes');
		}

		$voters = [];
		foreach (Server::get(VoteService::class)->list($poll->getId()) as $vote) {
			$voters[$vote->getUserId()] = $vote->getUser()->getType();
			if ($vote->getUserId() === 'externalvoter') {
				$this->assertSame($share->getDisplayName(), $vote->getUser()->getDisplayName());
			}
		}
		ksort($voters);
		$this->assertSame([
			'admin' => 'admin',
			'externalvoter' => 'external',
			self::READER => 'user',
			'unknownvoter' => 'deleted',
		], $voters);
	}
}
