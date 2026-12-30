<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Model\Settings\SystemSettings;
use OCA\Polls\Service\SystemService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\BackgroundJob\IJobList;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\Constants;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Tests for the search for users, groups and teams to share a poll with
 */
class UserSearchTest extends UnitTestCase {
	private const USER = 'polls_search_user';

	/** @var array<string, int> */
	private array $systemConfig = [];
	/** @var list<array> */
	private array $searchCalls = [];

	protected function setUp(): void {
		parent::setUp();
		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::USER)) {
			$userManager->createUser(self::USER, 'kE7!polls-search-test');
		}
		Server::get(IUserSession::class)->setUser($userManager->get('admin'));
		Server::get(UserSession::class)->cleanSession();
	}

	protected function tearDown(): void {
		Server::get(IUserManager::class)->get(self::USER)?->delete();
		parent::tearDown();
	}

	/**
	 * @param array $result Result of the search of Nextcloud
	 */
	private function getService(array $result = []): SystemService {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default = 0): int => $this->systemConfig[$key] ?? $default);

		$search = $this->createMock(ISearch::class);
		$search->method('search')->willReturnCallback(function (...$arguments) use ($result): array {
			$this->searchCalls[] = $arguments;
			return [$result, false];
		});

		return new SystemService(
			Server::get(IFactory::class),
			$search,
			Server::get(IJobList::class),
			Server::get(LoggerInterface::class),
			Server::get(ShareMapper::class),
			Server::get(VoteMapper::class),
			Server::get(UserMapper::class),
			new SystemSettings(Server::get(IAppConfig::class), $config, Server::get(UserSession::class)),
		);
	}

	private static function searchHit(string $userId): array {
		return ['label' => $userId, 'value' => ['shareType' => IShare::TYPE_USER, 'shareWith' => $userId]];
	}

	public function testDefaultLimit(): void {
		$this->getService()->getSiteUsersAndGroups('polls', [SystemService::TYPE_ALL]);

		$this->assertCount(1, $this->searchCalls);
		$this->assertSame(Constants::SHARING_MAX_AUTOCOMPLETE_RESULTS_DEFAULT, $this->searchCalls[0][3]);
	}

	public function testConfiguredLimit(): void {
		$this->systemConfig['sharing.maxAutocompleteResults'] = 7;
		$this->getService()->getSiteUsersAndGroups('polls', [IShare::TYPE_USER]);

		$this->assertSame(7, $this->searchCalls[0][3]);
	}

	public function testZeroFallsBackToDefaultLimit(): void {
		$this->systemConfig['sharing.maxAutocompleteResults'] = 0;
		$this->getService()->getSiteUsersAndGroups('polls', [IShare::TYPE_USER]);

		$this->assertSame(Constants::SHARING_MAX_AUTOCOMPLETE_RESULTS_DEFAULT, $this->searchCalls[0][3]);
	}

	public function testMinimumSearchLength(): void {
		$this->systemConfig['sharing.minSearchStringLength'] = 4;
		$service = $this->getService([
			'users' => [self::searchHit(self::USER)],
		]);

		$this->assertSame([], $service->getSiteUsersAndGroups('mül', [IShare::TYPE_USER]));
		$this->assertCount(0, $this->searchCalls);

		$this->assertCount(1, $service->getSiteUsersAndGroups('müll', [IShare::TYPE_USER]));
		$this->assertCount(1, $this->searchCalls);
	}

	/**
	 * Exact matches are listed first and contain everything needed for adding a share
	 */
	public function testResults(): void {
		$result = $this->getService([
			'exact' => ['users' => [self::searchHit(self::USER)]],
			'users' => [self::searchHit('admin')],
			'groups' => [self::searchHit('admin')],
		])->getSiteUsersAndGroups('polls', [SystemService::TYPE_ALL]);

		$this->assertSame(
			[['user', self::USER], ['user', 'admin'], ['group', 'admin']],
			array_map(static fn (array $item): array => [$item['type'], $item['userId']], $result),
		);

		foreach (['displayName', 'emailAddress', 'id', 'isGuest', 'isNoUser', 'subname', 'type', 'user', 'userId'] as $key) {
			$this->assertArrayHasKey($key, $result[0]);
		}
	}

	/**
	 * Every lookup of the groups of a user is expensive for user backends like LDAP
	 */
	public function testGroupsOfResultsAreNotLoaded(): void {
		$service = $this->getService(['users' => [self::searchHit(self::USER)]]);

		// the group manager caches the groups by user id after loading them
		$groupManager = Server::get(IGroupManager::class);
		$cache = new \ReflectionProperty($groupManager, 'cachedUserGroups');
		$cache->setValue($groupManager, []);

		$this->assertCount(1, $service->getSiteUsersAndGroups('polls', [IShare::TYPE_USER]));
		$this->assertArrayNotHasKey(self::USER, $cache->getValue($groupManager));
	}
}
