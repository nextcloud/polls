<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollGroup;
use OCA\Polls\Db\PollGroupMapper;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\V12\TableManager;
use OCA\Polls\Exceptions\ForbiddenException;
use OCA\Polls\Exceptions\NotFoundException;
use OCA\Polls\Service\PollGroupService;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

class PollGroupSharesTest extends UnitTestCase {
	private const MEMBER = 'pollgroupmember';

	private ShareService $shareService;
	private ShareMapper $shareMapper;
	private PollMapper $pollMapper;
	private PollGroupMapper $pollGroupMapper;

	private Poll $poll;
	private PollGroup $pollGroup;

	protected function setUp(): void {
		parent::setUp();
		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::MEMBER)) {
			$userManager->createUser(self::MEMBER, 'Kq7!vexing-Tapir-41');
		}
		Server::get(IUserSession::class)->setUser($userManager->get('admin'));
		Server::get(UserSession::class)->cleanSession();

		$this->shareService = Server::get(ShareService::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->pollMapper = Server::get(PollMapper::class);
		$this->pollGroupMapper = Server::get(PollGroupMapper::class);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$this->poll = $this->pollMapper->insert($poll);
		$this->pollGroup = Server::get(PollGroupService::class)->addPollToPollGroup(
			$this->poll->getId(),
			pollGroupName: 'Shared group',
		);
	}

	protected function tearDown(): void {
		foreach ($this->shareMapper->findByPollGroup($this->pollGroup->getId(), true) as $share) {
			$this->shareMapper->delete($share);
		}
		$this->pollGroupMapper->removePollFromGroup($this->poll->getId(), $this->pollGroup->getId());
		$this->pollGroupMapper->delete($this->pollGroup);
		$this->pollMapper->delete($this->poll);
		Server::get(IUserManager::class)->get(self::MEMBER)?->delete();
		parent::tearDown();
	}

	private function addShare(string $userId = self::MEMBER): Share {
		return $this->shareService->add($this->pollGroup->getId(), Share::TYPE_USER, $userId, purpose: 'pollGroup');
	}

	private function giveGroupToSomebodyElse(): void {
		$this->pollGroup->setOwner(self::MEMBER);
		$this->pollGroupMapper->update($this->pollGroup);
	}

	private function listUserIds(): array {
		$userIds = array_map(
			fn (Share $share) => $share->getUserId(),
			$this->shareService->list($this->pollGroup->getId(), 'pollGroup')
		);
		sort($userIds);
		return $userIds;
	}

	public function testAddedSharesAreListed(): void {
		$share = $this->addShare();
		$this->addShare('admin');

		$this->assertSame(self::MEMBER, $share->getUserId());
		$this->assertSame($this->pollGroup->getId(), $share->getGroupId());
		$this->assertSame(0, $share->getPollId());
		$this->assertSame(self::MEMBER, $share->jsonSerialize()['user']['id']);
		$this->assertSame(['admin', self::MEMBER], $this->listUserIds());
	}

	public function testAddingAgainReturnsExistingShare(): void {
		$this->assertSame($this->addShare()->getId(), $this->addShare()->getId());
	}

	public function testAddingAgainRestoresDeletedShareOfTheGroup(): void {
		$share = $this->addShare();
		$share->setDeleted(time());
		$this->shareMapper->update($share);
		$this->assertSame([], $this->listUserIds());

		$restored = $this->addShare();
		$this->assertSame($share->getId(), $restored->getId());
		$this->assertSame([self::MEMBER], $this->listUserIds());
	}

	public function testAddIsForbiddenForForeignGroup(): void {
		$this->giveGroupToSomebodyElse();
		try {
			$this->addShare('admin');
			$this->fail('Share was added to a foreign poll group');
		} catch (ForbiddenException) {
			$this->assertSame([], $this->shareMapper->findByPollGroup($this->pollGroup->getId(), true));
		}
	}

	public function testListIsEmptyForForeignGroup(): void {
		$this->addShare();
		$this->giveGroupToSomebodyElse();
		$this->assertSame([], $this->listUserIds());
	}

	public function testAddToMissingGroupThrows(): void {
		$this->expectException(NotFoundException::class);
		$this->shareService->add(PHP_INT_MAX, Share::TYPE_USER, 'admin', purpose: 'pollGroup');
	}

	/**
	 * Version 9.3.0 stored shares of poll groups without the user
	 */
	public function testSharesWithoutUserAreRemoved(): void {
		$valid = $this->addShare();
		$connection = Server::get(IDBConnection::class);
		$query = $connection->getQueryBuilder();
		$query->insert(Share::TABLE)
			->setValue('group_id', $query->createNamedParameter($this->pollGroup->getId()))
			->setValue('type', $query->createNamedParameter(Share::TYPE_USER))
			->setValue('token', $query->createNamedParameter('brokenGroupShare'))
			->setValue('display_name', $query->createNamedParameter('Somebody'))
			->executeStatement();
		$this->assertCount(2, $this->shareMapper->findByPollGroup($this->pollGroup->getId()));

		// a one-time correction and no regular cleanup
		$tableManager = Server::get(TableManager::class);
		$tableManager->removeOrphaned();
		$this->assertCount(2, $this->shareMapper->findByPollGroup($this->pollGroup->getId()));

		$tableManager->removeInvalidPollGroupShares();
		$shares = $this->shareMapper->findByPollGroup($this->pollGroup->getId());
		$this->assertSame([$valid->getId()], array_map(fn (Share $share) => $share->getId(), $shares));
	}
}
