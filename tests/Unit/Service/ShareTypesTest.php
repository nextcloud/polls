<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Db\V12\IndexManager;
use OCA\Polls\Migration\V12\TableSchema;
use OCA\Polls\Model\Settings\SystemSettings;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * Users, groups, teams and contact groups may have the same id
 */
class ShareTypesTest extends UnitTestCase {
	private const NAME = 'sharetypesname';

	private ShareService $shareService;
	private ShareMapper $shareMapper;
	private PollMapper $pollMapper;
	private SystemSettings $originalSystemSettings;
	private Poll $poll;

	protected function setUp(): void {
		parent::setUp();
		$this->originalSystemSettings = Server::get(SystemSettings::class);
		$settingsMock = $this->createMock(SystemSettings::class);
		$settingsMock->method('getShareCreateAllowed')->willReturn(true);
		$settingsMock->method('getExternalShareCreationAllowed')->willReturn(true);
		\OC::$server->registerService(SystemSettings::class, fn () => $settingsMock);

		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::NAME)) {
			$userManager->createUser(self::NAME, 'Kq7!vexing-Tapir-41');
		}
		Server::get(IGroupManager::class)->createGroup(self::NAME);
		$this->login('admin');

		$this->shareService = Server::get(ShareService::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->pollMapper = Server::get(PollMapper::class);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setAccess(Poll::ACCESS_PRIVATE);
		$poll->setDeleted(0);
		$this->poll = $this->pollMapper->insert($poll);
	}

	protected function tearDown(): void {
		$this->login('admin');
		foreach ($this->shareMapper->findByPoll($this->poll->getId(), getDeleted: true) as $share) {
			$this->shareMapper->delete($share);
		}
		$this->pollMapper->delete($this->poll);
		Server::get(IUserManager::class)->get(self::NAME)?->delete();
		Server::get(IGroupManager::class)->get(self::NAME)?->delete();
		$original = $this->originalSystemSettings;
		\OC::$server->registerService(SystemSettings::class, fn () => $original);
		parent::tearDown();
	}

	private function login(string $userId): void {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($userId));
		Server::get(UserSession::class)->cleanSession();
	}

	private function add(string $type): Share {
		return $this->shareService->add($this->poll->getId(), $type, self::NAME);
	}

	private function listTypes(): array {
		$types = array_map(
			fn (Share $share) => $share->getType(),
			$this->shareMapper->findByPoll($this->poll->getId())
		);
		sort($types);
		return $types;
	}

	public function testUserAndGroupWithSameIdCanBeAdded(): void {
		$group = $this->add(Share::TYPE_GROUP);
		$user = $this->add(Share::TYPE_USER);

		$this->assertNotSame($group->getId(), $user->getId());
		$this->assertSame([Share::TYPE_GROUP, Share::TYPE_USER], $this->listTypes());

		// adding again does not change anything
		$this->assertSame($group->getId(), $this->add(Share::TYPE_GROUP)->getId());
		$this->assertSame($user->getId(), $this->add(Share::TYPE_USER)->getId());
		$this->assertSame($user->getId(), $this->shareMapper->findByPollAndUser($this->poll->getId(), self::NAME)->getId());
	}

	/**
	 * An existing share of the poll admin must not lead to a second share as a user
	 */
	public function testPollAdminCanNotBeAddedAgainAsUser(): void {
		$share = $this->add(Share::TYPE_USER);
		$share->setType(Share::TYPE_ADMIN);
		$this->shareMapper->update($share);

		$this->assertSame($share->getId(), $this->add(Share::TYPE_USER)->getId());
		$this->assertSame([Share::TYPE_ADMIN], $this->listTypes());
	}

	/**
	 * Adding a user must not restore the access of a whole group
	 */
	public function testAddingUserDoesNotRestoreDeletedGroupShare(): void {
		$group = $this->add(Share::TYPE_GROUP);
		$group->setDeleted(time());
		$this->shareMapper->update($group);

		$this->assertSame(Share::TYPE_USER, $this->add(Share::TYPE_USER)->getType());
		$this->assertSame([Share::TYPE_USER], $this->listTypes());
	}

	public function testRoleIsNotAffectedByGroupShareWithSameId(): void {
		$this->add(Share::TYPE_GROUP);
		$user = $this->add(Share::TYPE_USER);
		$user->setType(Share::TYPE_ADMIN);
		$this->shareMapper->update($user);

		$this->login(self::NAME);
		$poll = $this->pollMapper->get($this->poll->getId());
		$this->assertSame(Poll::ROLE_ADMIN, $poll->getUserRole());
		$this->assertSame($user->getToken(), $poll->getShareToken());
		$this->assertSame(
			Share::TYPE_ADMIN,
			Server::get(UserMapper::class)->getUser(self::NAME, $this->poll->getId())->getType()
		);
		$this->assertCount(1, array_filter(
			$this->pollMapper->findForMe(self::NAME),
			fn (Poll $poll) => $poll->getId() === $this->poll->getId()
		));
	}

	/**
	 * The former unique index without the share type has to be replaced while updating
	 */
	public function testFormerUniqueIndexIsReplaced(): void {
		$connection = Server::get(IDBConnection::class);
		$tableName = Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_') . Share::TABLE;
		$former = TableSchema::GONE_UNIQUE_INDICES[Share::TABLE][0];
		$current = TableSchema::UNIQUE_INDICES[Share::TABLE]['UNIQ_shares']['columns'];

		$schema = $connection->createSchema();
		$table = $schema->getTable($tableName);
		foreach ($table->getIndexes() as $index) {
			if ($index->isUnique() && $index->getUnquotedColumns() === $current) {
				$table->dropIndex($index->getName());
			}
		}
		$table->addUniqueIndex($former);
		$connection->migrateToSchema($schema);

		Server::get(IndexManager::class)->ensureUniqueIndices();

		$uniqueIndices = [];
		foreach ($connection->createSchema()->getTable($tableName)->getIndexes() as $index) {
			if ($index->isUnique()) {
				$uniqueIndices[] = $index->getUnquotedColumns();
			}
		}
		$this->assertContains($current, $uniqueIndices);
		$this->assertNotContains($former, $uniqueIndices);
	}
}
