<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\SetupChecks;

use OCA\Polls\Db\Preferences;
use OCA\Polls\Db\V12\IndexManager;
use OCA\Polls\Db\V12\TableManager;
use OCA\Polls\Db\Watch;
use OCA\Polls\SetupChecks\UniqueIndices;
use OCP\IDBConnection;
use OCP\Server;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

class UniqueIndicesTest extends TestCase {
	private const USER_ID = 'polls_duplicate_user';
	private IDBConnection $connection;
	private IndexManager $indexManager;
	private TableManager $tableManager;
	private UniqueIndices $setupCheck;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->indexManager = Server::get(IndexManager::class);
		$this->tableManager = Server::get(TableManager::class);
		$this->setupCheck = Server::get(UniqueIndices::class);
	}

	protected function tearDown(): void {
		$query = $this->connection->getQueryBuilder();
		$query->delete(Preferences::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter(self::USER_ID)))
			->executeStatement();
		$this->indexManager->ensureUniqueIndices();
		parent::tearDown();
	}

	public function testMissingIndicesAreReportedAndRestored(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->setupCheck->run()->getSeverity());

		$this->indexManager->createSchema();
		$this->indexManager->removeUniqueIndicesFromTable(Preferences::TABLE);
		$this->indexManager->removeUniqueIndicesFromTable(Watch::TABLE);
		$this->indexManager->migrateToSchema();
		$this->insertPreferences(1);
		$this->insertPreferences(2);

		// A failure in one table must not affect other tables
		$this->indexManager->ensureUniqueIndices();
		$this->assertSame([Preferences::TABLE], array_keys($this->indexManager->getMissingUniqueIndices()));
		$this->assertSame(SetupResult::ERROR, $this->setupCheck->run()->getSeverity());

		$this->tableManager->createSchema();
		$this->tableManager->deleteAllDuplicates();
		$this->assertSame([2], $this->getTimestamps(), 'The newest record has to be kept');

		$this->indexManager->ensureUniqueIndices();
		$this->assertSame(SetupResult::SUCCESS, $this->setupCheck->run()->getSeverity());
	}

	private function insertPreferences(int $timestamp): void {
		$query = $this->connection->getQueryBuilder();
		$query->insert(Preferences::TABLE)
			->values([
				'user_id' => $query->createNamedParameter(self::USER_ID),
				'timestamp' => $query->createNamedParameter($timestamp),
				'preferences' => $query->createNamedParameter('{}'),
			])
			->executeStatement();
	}

	/**
	 * @return int[]
	 */
	private function getTimestamps(): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('timestamp')
			->from(Preferences::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter(self::USER_ID)));
		return array_map('intval', array_column($query->executeQuery()->fetchAll(), 'timestamp'));
	}
}
