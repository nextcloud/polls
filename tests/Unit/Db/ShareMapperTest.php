<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Db;

use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\Server;

class ShareMapperTest extends UnitTestCase {
	private ShareMapper $shareMapper;
	private PollMapper $pollMapper;
	/** @var Poll[] $polls */
	private array $polls = [];
	/** @var Share[] $shares */
	private array $shares = [];

	protected function setUp(): void {
		parent::setUp();
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->pollMapper = Server::get(PollMapper::class);

		$this->polls = [
			$this->fm->instance('OCA\Polls\Db\Poll'),
		];

		foreach ($this->polls as &$poll) {
			$poll = $this->pollMapper->insert($poll);

			for ($count = 0; $count < 2; $count++) {
				/** @var Share $share */
				$share = $this->fm->instance('OCA\Polls\Db\Share');
				$share->setPollId($poll->getId());
				array_push($this->shares, $this->shareMapper->insert($share));
			}
		}
		unset($poll);
	}

	public function testGetURLWithNoPollId(): void {
		$share = new Share();
		$this->assertEmpty($share->getURL(), 'URL must be empty when no poll ID is set');
	}

	public function testGetURLForInternalShare(): void {
		foreach ($this->shares as $share) {
			// Factory creates TYPE_USER shares which use the internal vote route
			$url = $share->getURL();
			$this->assertNotEmpty($url, 'URL must not be empty for a share with a poll ID');
			$this->assertStringContainsString(
				'/apps/polls/vote/' . $share->getPollId(),
				$url,
				'Internal share URL must contain /apps/polls/vote/{pollId}',
			);
		}
	}

	public function testGetURLForPublicShare(): void {
		foreach ($this->polls as $poll) {
			$share = new Share();
			$share->setType(Share::TYPE_EMAIL);
			$share->setPollId($poll->getId());
			$share->setToken(bin2hex(random_bytes(16)));
			$share->setUserId('test@example.com');
			$share->setEmailAddress('test@example.com');

			$share = $this->shareMapper->insert($share);
			array_push($this->shares, $share);

			$url = $share->getURL();
			$this->assertNotEmpty($url, 'URL must not be empty for a public share');
			$this->assertStringContainsString(
				'/apps/polls/s/' . $share->getToken(),
				$url,
				'Public share URL must contain /apps/polls/s/{token}',
			);
		}
	}

	public function testFindByPoll(): void {
		foreach ($this->polls as $poll) {
			$this->assertGreaterThan(0, count($this->shareMapper->findByPoll($poll->getId())));
		}
	}

	public function testFindByToken(): void {
		foreach ($this->shares as $share) {
			$this->assertInstanceOf(Share::class, $this->shareMapper->findByToken($share->getToken()));
		}
	}

	public function testFindByTokenContainsPollOwner(): void {
		$share = $this->shareMapper->findByToken($this->shares[0]->getToken());
		$this->assertSame($this->polls[0]->getOwner(), $share->getPollOwnerId());
	}

	public function testFindByTokenOfPollGroupShareHasNoPollOwner(): void {
		/** @var Share $share */
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId(0);
		$share->setGroupId(PHP_INT_MAX >> 33);
		$share = $this->shareMapper->insert($share);
		$this->shares[] = $share;

		$this->assertEmpty($this->shareMapper->findByToken($share->getToken())->getPollOwnerId());
	}

	public function testFindByPollAndUser(): void {
		foreach ($this->shares as $share) {
			$this->assertInstanceOf(
				Share::class,
				$this->shareMapper->findByPollAndUser($share->getPollId(), $share->getUserId())
			);
		}
	}

	/**
	 * @return array<string, array{int, bool}>
	 */
	public static function anonymousProvider(): array {
		return [
			'not anonymous' => [0, true],
			'anonymous' => [1, true],
			'locked anonymous' => [-1, false],
		];
	}

	/**
	 * @dataProvider anonymousProvider
	 */
	public function testVotedIsHiddenInLockedAnonymousPolls(int $anonymous, bool $expected): void {
		$poll = $this->polls[0];
		$poll->setAnonymous($anonymous);
		$this->pollMapper->update($poll);

		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($poll->getId());
		$share->setType(Share::TYPE_EXTERNAL);
		$share->setUserId('voter');
		$share = $this->shareMapper->insert($share);

		$vote = $this->fm->instance('OCA\Polls\Db\Vote');
		$vote->setPollId($poll->getId());
		$vote->setUserId('voter');
		Server::get(VoteMapper::class)->insert($vote);

		$this->assertSame($expected, $this->shareMapper->findByToken($share->getToken())->jsonSerialize()['voted']);
	}

	public function testFindByPollNotInvited(): void {
		foreach ($this->polls as $poll) {
			// shares were inserted with invitationSent = 0
			$this->assertGreaterThan(0, count($this->shareMapper->findByPollNotInvited($poll->getId())));
		}
	}

	public function testFindByPollUnreminded(): void {
		foreach ($this->polls as $poll) {
			// reminderSent defaults to 0
			$this->assertGreaterThan(0, count($this->shareMapper->findByPollUnreminded($poll->getId())));
		}
	}

	public function testUpdate(): void {
		foreach ($this->shares as &$share) {
			$share->setDisplayName('Updated Name');
			$this->assertInstanceOf(Share::class, $this->shareMapper->update($share));
		}
		unset($share);
	}

	public function testDelete(): void {
		foreach ($this->shares as $share) {
			$this->assertInstanceOf(Share::class, $this->shareMapper->delete($share));
		}
		$this->shares = [];
	}

	public function testDeleteByIdAndType(): void {
		$this->expectNotToPerformAssertions();
		foreach ($this->shares as $share) {
			$this->shareMapper->deleteByIdAndType($share->getUserId(), $share->getType());
		}
		$this->shares = [];
	}

	public function tearDown(): void {
		parent::tearDown();
		foreach ($this->shares as $share) {
			$this->shareMapper->delete($share);
		}
		foreach ($this->polls as $poll) {
			$this->pollMapper->delete($poll);
		}
	}
}
