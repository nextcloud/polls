<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Command\Db;

use Doctrine\DBAL\Schema\Schema;
use OCA\Polls\Command\Command;
use OCA\Polls\Db\V12\IndexManager;
use OCA\Polls\Db\V12\TableManager;
use OCP\IDBConnection;

/**
 * @psalm-api
 */
class CreateIndices extends Command {
	protected string $name = parent::NAME_PREFIX . 'index:create';
	protected string $description = 'Add unique indices and foreign key constraints';
	protected array $operationHints = [
		'Removes duplicates and orphaned records.',
		'Adds unique indices and foreign key constraints.',
		'To create the optional indices, run the command \'occ db:add-missing-indices\'',
	];

	public function __construct(
		private IndexManager $indexManager,
		private TableManager $tableManager,
		private IDBConnection $connection,
		private Schema $schema,
	) {
		parent::__construct();
	}

	protected function runCommands(): int {
		// Duplicates and orphaned records prevent the creation of indices and constraints
		$this->cleanTables();

		// create indices and constraints
		// secure, that the schema is updated to the current status
		$this->schema = $this->connection->createSchema();
		$this->indexManager->setSchema($this->schema);
		$this->addForeignKeyConstraints();
		$this->addUniqueIndices();
		$this->connection->migrateToSchema($this->schema);
		$this->listExistingIndices();

		return 0;
	}

	private function cleanTables(): void {
		$this->printComment('Remove orphaned records and duplicates');
		$this->tableManager->createSchema();
		// Votes and options are compared by their hashes, so they have to be valid
		$this->printInfo($this->tableManager->updateHashes(), ' - ');
		$this->printInfo($this->tableManager->removeOrphaned(), ' - ');
		$this->printInfo($this->tableManager->deleteAllDuplicates(), ' - ');
	}

	private function listExistingIndices(): void {
		$this->printComment('Existing indices:');
		$messages = $this->indexManager->listExistingIndices();
		$this->printInfo($messages, ' - ');
	}
	/**
	 * add an on delete fk contraint to all tables referencing the main polls table
	 */
	private function addForeignKeyConstraints(): void {
		$this->printComment('Add foreign key constraints');
		$messages = $this->indexManager->createForeignKeyConstraints();
		$this->printInfo($messages, ' - ');
	}

	/**
	 * Create index for $table
	 */
	private function addUniqueIndices(): void {
		$this->printComment('Add indices');
		$messages = $this->indexManager->createUniqueIndices();
		$this->printInfo($messages, ' - ');
	}
}
