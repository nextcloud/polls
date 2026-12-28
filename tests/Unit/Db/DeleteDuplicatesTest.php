<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Db;

use OCA\Polls\Db\Poll;
use OCA\Polls\Db\V12\TableManager;
use OCA\Polls\Db\Vote;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class DeleteDuplicatesTest extends TestCase {
	private IDBConnection $connection;
	private int $pollId;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = Server::get(IDBConnection::class);
		$this->pollId = $this->insert(Poll::TABLE, ['type' => 'textPoll', 'title' => 'Duplicates', 'owner' => 'admin']);
	}

	protected function tearDown(): void {
		foreach ([Vote::TABLE => 'poll_id', Poll::TABLE => 'id'] as $table => $column) {
			$query = $this->connection->getQueryBuilder();
			$query->delete($table)
				->where($query->expr()->eq($column, $query->createNamedParameter($this->pollId)))
				->executeStatement();
		}
		parent::tearDown();
	}

	/**
	 * NULL values bypass the unique index, so duplicates are possible although the index exists
	 */
	public function testDuplicatesWithNullAreDeletedDespiteOfUniqueIndex(): void {
		$this->insertVote('user1', null);
		$this->insertVote('user1', '');
		$newest = $this->insertVote('user1', null);
		$otherUser = $this->insertVote('user2', null);
		$otherHash = $this->insertVote('user1', 'hash');

		$tableManager = Server::get(TableManager::class);
		$tableManager->createSchema();
		$tableManager->deleteAllDuplicates();

		$query = $this->connection->getQueryBuilder();
		$query->select('id')
			->from(Vote::TABLE)
			->where($query->expr()->eq('poll_id', $query->createNamedParameter($this->pollId)))
			->orderBy('id');
		$ids = array_map('intval', array_column($query->executeQuery()->fetchAll(), 'id'));
		$this->assertSame([$newest, $otherUser, $otherHash], $ids);
	}

	private function insertVote(string $userId, ?string $hash): int {
		return $this->insert(Vote::TABLE, ['poll_id' => $this->pollId, 'user_id' => $userId, 'vote_option_hash' => $hash]);
	}

	private function insert(string $table, array $values): int {
		$query = $this->connection->getQueryBuilder();
		$query->insert($table);
		foreach ($values as $column => $value) {
			$query->setValue($column, $query->createNamedParameter($value));
		}
		$query->executeStatement();
		return $query->getLastInsertId();
	}
}
