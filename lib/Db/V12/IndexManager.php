<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Db\V12;

use Doctrine\DBAL\Schema\Exception\IndexAlreadyExists;
use Doctrine\DBAL\Schema\Exception\IndexDoesNotExist;
use Exception;
use OCA\Polls\Migration\V12\TableSchema;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/** @psalm-suppress UnusedClass */
class IndexManager extends DbManager {

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected IConfig $config,
		protected IDBConnection $connection,
		protected LoggerInterface $logger,
	) {
		parent::__construct($config, $connection, $logger);
	}

	/**
	 * Check if two column lists match, ignoring order.
	 * @param string[] $existing list of columns in existing index
	 * @param string[] $expected list of columns in expected index definition
	 * @return bool true if the lists match, false otherwise
	 */
	private function columnsMatch(array $existing, array $expected): bool {
		sort($existing);
		sort($expected);
		return $existing === $expected;
	}

	/**
	 * Create optional indices
	 * Usually they should be created by the AddMissingIndicesListener
	 * or on first time installation of polls.
	 *
	 * @return string[] logged messages
	 */
	public function createOptionalIndices(): array {
		$messages = [];

		foreach (TableSchema::OPTIONAL_INDICES as $table => $indices) {
			foreach ($indices as $name => $definition) {
				$messages[] = $this->createIndex($table, $name, $definition['columns']);
			}
		}

		return $messages;
	}

	/**
	 * add 'on delete' fk contraints to all tables referencing the main polls table
	 * Foreign key constraints are crucial for the correct operation of the polls app.
	 * This for they have to be updated on every update.
	 *
	 * @return string[] logged messages
	 */
	public function createForeignKeyConstraints(): array {
		$messages = [];

		foreach (TableSchema::FK_INDICES as $parent => $child) {
			foreach ($child as $table => $childTable) {
				$messages[] = $this->createForeignKeyConstraint($parent, $table, $childTable['constraintColumn']);
			}
		}

		return $messages;
	}

	/**
	 * add one 'on delete' fk contraint
	 *
	 * @param string $parentTableName name of referred table
	 * @param string $childTableName name of referring table
	 * @return string log message
	 */
	public function createForeignKeyConstraint(string $parentTableName, string $childTableName, string $constraintColumn): string {
		$this->needsSchema();
		$parentTableName = $this->getTableName($parentTableName);
		$childTableName = $this->getTableName($childTableName);

		$parentTable = $this->schema->getTable($parentTableName);
		$childTable = $this->schema->getTable($childTableName);

		if ($this->hasForeignKey($childTableName, $parentTableName, $constraintColumn)) {
			return 'Foreign key ' . $childTableName . '[' . $constraintColumn . '] -> ' . $parentTableName . '[id] already exists';
		}

		// $parentTable is always of the same concrete type as $childTable, since both
		// originate from the same schema instance ($this->schema).
		/**
		 * @psalm-suppress UndefinedClass ITable only exists since Nextcloud 35
		 * @psalm-suppress TypeDoesNotContainType ITable only exists since Nextcloud 35
		 */
		if ($childTable instanceof \OCP\DB\Schema\ITable) {
			/** @var \OCP\DB\Schema\ITable $parentTable */
			$this->addForeignKeyConstraintOnITable($childTable, $parentTable, $constraintColumn);
		} else {
			/**
			 * @var \Doctrine\DBAL\Schema\Table $parentTable
			 * @psalm-suppress UnnecessaryVarAnnotation needed for NC35, where $parentTable is still Table|ITable here
			 */
			$this->addForeignKeyConstraintOnTable($childTable, $parentTable, $constraintColumn);
		}
		return 'Added ' . $parentTableName . '[' . $constraintColumn . '] <- ' . $childTableName . '[id]';
	}

	private function hasForeignKey(string $prefixedChildTable, string $prefixedParentTable, string $constraintColumn): bool {
		foreach ($this->schema->getTable($prefixedChildTable)->getForeignKeys() as $fk) {
			if ($fk->getForeignTableName() === $prefixedParentTable
				&& $fk->getLocalColumns() === [$constraintColumn]
				&& $fk->getForeignColumns() === ['id']
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get all foreign keys, which do not exist in the database
	 *
	 * @return array<string, list<string>> list of the constraint columns, by unprefixed table name
	 */
	public function getMissingForeignKeys(): array {
		$this->createSchema();
		$missing = [];

		foreach (TableSchema::FK_INDICES as $parentTable => $children) {
			foreach ($children as $tableName => $definition) {
				$prefixedTable = $this->getTableName($tableName);
				if ($this->schema->hasTable($prefixedTable)
					&& !$this->hasForeignKey($prefixedTable, $this->getTableName($parentTable), $definition['constraintColumn'])
				) {
					$missing[$tableName][] = $definition['constraintColumn'];
				}
			}
		}

		return $missing;
	}

	/**
	 * Dedicated helper so Psalm resolves against OCP\DB\Schema\ITable exclusively.
	 * Calling addForeignKeyConstraint() directly on a variable typed as
	 * Doctrine\DBAL\Schema\Table|OCP\DB\Schema\ITable makes Psalm consider a
	 * hypothetical Table&ITable hybrid (Table is not final), which it then
	 * rejects against both signatures. A strictly-typed parameter sidesteps that.
	 *
	 * @psalm-suppress UndefinedClass ITable only exists since Nextcloud 35
	 * @psalm-suppress UnusedMethod unreachable on NC < 35, where ITable does not exist
	 */
	private function addForeignKeyConstraintOnITable(\OCP\DB\Schema\ITable $childTable, \OCP\DB\Schema\ITable $parentTable, string $constraintColumn): void {
		$childTable->addForeignKeyConstraint($parentTable, [$constraintColumn], ['id'], ['onDelete' => 'CASCADE']);
	}

	/** @see self::addForeignKeyConstraintOnITable() */
	private function addForeignKeyConstraintOnTable(\Doctrine\DBAL\Schema\Table $childTable, \Doctrine\DBAL\Schema\Table $parentTable, string $constraintColumn): void {
		$childTable->addForeignKeyConstraint($parentTable, [$constraintColumn], ['id'], ['onDelete' => 'CASCADE']);
	}

	/**
	 * @return string[]
	 *
	 * @psalm-return list{0?: string,...}
	 */
	public function listExistingIndices(): array {
		$this->needsSchema();
		$messages = [];

		foreach (array_keys(TableSchema::TABLES) as $tableName) {
			$tableName = $this->getTableName($tableName);

			if ($this->schema->hasTable($tableName)) {
				$table = $this->schema->getTable($tableName);

				foreach ($table->getIndexes() as $index) {
					$messages[] = $tableName . ' - ' . $index->getName() . ' (' . implode(',', $index->getColumns()) . ')';
				}
			}
		}
		return $messages;
	}

	/**
	 * remove all foreign keys
	 *
	 * @return string[] logged messages
	 */
	public function removeAllForeignKeyConstraints(): array {
		$messages = [];

		foreach (TableSchema::FK_INDICES as $child) {
			foreach (array_keys($child) as $table) {
				$messages = array_merge($messages, $this->removeForeignKeysFromTable($table));
			}
		}

		return $messages;
	}

	/**
	 * remove all generic indices
	 *
	 * @return string[] logged messages
	 */
	public function removeAllGenericIndices(): array {
		$messages = [];

		foreach (array_keys(TableSchema::TABLES) as $table) {
			$messages = array_merge($messages, $this->removeGenericIndicesFromTable($table));
		}

		return $messages;
	}
	/**
	 * remove all generic indices
	 *
	 * @return string[] logged messages
	 */
	public function removeNamedIndices(): array {
		$messages = [];

		foreach (TableSchema::OPTIONAL_INDICES as $table => $indices) {
			foreach (array_keys($indices) as $name) {
				$message = $this->removeNamedIndexFromTable($table, $name);
				if ($message !== null && $message !== '') {
					$messages[] = $message;
				}
			}
		}

		return $messages;
	}

	/**
	 * Remove indices listed in TableSchema::GONE_INDICES and TableSchema::GONE_GENERIC_INDICES
	 *
	 * @return string[] logged messages
	 */
	public function removeObsoleteIndices(): array {
		$this->needsSchema();
		$messages = [];
		$dropped = false;

		foreach (TableSchema::GONE_INDICES as $tableName => $indexNames) {
			foreach ($indexNames as $indexName) {
				$message = $this->removeNamedIndexFromTable($tableName, $indexName);
				if ($message !== null) {
					$dropped = true;
					$messages[] = $message;
				}
			}
		}

		foreach (array_keys(TableSchema::GONE_GENERIC_INDICES) as $tableName) {
			$removed = $this->removeGoneGenericIndices($tableName);
			if ($removed) {
				$dropped = true;
				$messages = array_merge($messages, $removed);
			}
		}

		if (!$dropped) {
			$messages[] = 'No obsolete indices found';
		}

		return $messages;
	}

	/**
	 * remove all unique indices
	 *
	 * @return string[] logged messages
	 */
	public function removeAllUniqueIndices(): array {
		$messages = [];

		foreach (array_keys(TableSchema::UNIQUE_INDICES) as $tableName) {
			$messages = array_merge($messages, $this->removeUniqueIndicesFromTable($tableName));
		}

		return $messages;
	}

	/**
	 * remove all foreign keys from $tableName
	 *
	 * @param string $tableName name of table to remove fk from
	 * @return string[] logged messages
	 */
	public function removeForeignKeysFromTable(string $tableName): array {
		$this->needsSchema();
		$tableName = $this->getTableName($tableName);
		$messages = [];

		if ($this->schema->hasTable($tableName)) {

			$table = $this->schema->getTable($tableName);

			foreach ($table->getForeignKeys() as $foreignKey) {
				$table->removeForeignKey($foreignKey->getName());
				$messages[] = 'Removed ' . $foreignKey->getName() . ' from ' . $tableName;
			}
		}

		return $messages;
	}

	/**
	 * remove all UNIQUE indices from $table
	 *
	 * @param string $tableName table name of table to remove unique incices from
	 * @return string[] logged messages
	 */
	public function removeUniqueIndicesFromTable(string $tableName): array {
		$this->needsSchema();
		$tableName = $this->getTableName($tableName);
		$messages = [];

		if ($this->schema->hasTable($tableName)) {

			$table = $this->schema->getTable($tableName);

			foreach ($table->getIndexes() as $index) {
				if ($index->isUnique() && !$index->isPrimary()) {
					$table->dropIndex($index->getName());
					$messages[] = 'Removed ' . $index->getName() . ' from ' . $tableName;
				}
			}
		}
		return $messages;
	}

	/**
	 * remove all generic indices from $table
	 *
	 * @param string $tableName table name of table to remove incices from
	 * @return string[] logged messages
	 */
	public function removeGenericIndicesFromTable(string $tableName): array {
		$this->needsSchema();
		$tableName = $this->getTableName($tableName);
		$messages = [];

		if ($this->schema->hasTable($tableName)) {

			$table = $this->schema->getTable($tableName);

			foreach ($table->getIndexes() as $index) {
				if (strpos($index->getName(), 'IDX_') === 0) {
					try {
						$messages[] = 'Remove ' . $index->getName() . ' from ' . $tableName;
						$table->dropIndex($index->getName());
					} catch (Exception $e) {
						/**
						 * If this fails, it is not a generic index, skip it
						 *
						 * This can happen if the index is already removed
						 * For some strange reason, an index name is
						 * reported, although it does not exist anymore
						 */
						continue;
					}
				}
			}
		}
		return $messages;
	}

	/**
	 * remove all generic indices from $table
	 *
	 * @param string $tableName table name of table to remove the index from
	 * @param string $indexName name of index to remove
	 *
	 * @return null|string
	 */
	public function removeNamedIndexFromTable(string $tableName, string $indexName): ?string {
		$this->needsSchema();
		$tableName = $this->getTableName($tableName);
		$message = null;

		try {
			if ($this->schema->hasTable($tableName)) {
				$table = $this->schema->getTable($tableName);
				$table->dropIndex($indexName);
				$message = 'Removed ' . $indexName . ' from ' . $tableName;
			}
		} catch (IndexDoesNotExist $e) {
			// common index does not exist, skip it
			$message = 'Skipped - Index ' . $indexName . ' does not exist in ' . $tableName;
		}
		return $message;
	}

	/**
	 * Create one index for a table, replacing any conflicting index by name or columns.
	 *
	 * If $indexName is empty, only the columns are checked (Doctrine auto-generates the name).
	 *
	 * @param string $tableName name of table to add the index to
	 * @param string $indexName index name, or empty string to let Doctrine auto-generate
	 * @param string[] $columns columns to include in the index
	 * @param bool $unique create a unique index
	 * @return string message
	 */
	public function createIndex(string $tableName, string $indexName, array $columns, bool $unique = false): string {
		$this->needsSchema();
		$prefixedTable = $this->getTableName($tableName);

		// Skip creation, if table does not exist
		if (!$this->schema->hasTable($prefixedTable)) {
			return 'Table ' . $prefixedTable . ' does not exist';
		}

		$table = $this->schema->getTable($prefixedTable);
		$hasName = $indexName !== '';
		$type = $unique ? 'unique index' : 'index';
		$message = [];

		// Check by name: if a named index already exists, verify its columns
		if ($hasName && $table->hasIndex($indexName)) {
			if ($this->columnsMatch($table->getIndex($indexName)->getUnquotedColumns(), $columns)) {
				// Named index with same columns already exists, skip creation and return success message
				return ucfirst($type) . ' ' . $indexName . ' with correct configuration already exists in ' . $tableName . '. Skip creation.';
			}
			// Drop if named index with same name but different columns exists
			$table->dropIndex($indexName);
			$message[] = 'Dropped ' . $type . ' ' . $indexName . ' from ' . $tableName . ' (definition mismatch)';
		}

		// Check by columns: look further for any existing index with same uniqueness and same columns
		foreach ($table->getIndexes() as $index) {
			if ($index->isUnique() === $unique && $this->columnsMatch($index->getUnquotedColumns(), $columns)) {
				if (!$hasName) {
					// If index is unnamed and index with matching configuraton is found, skip creation and return success message
					return ucfirst($type) . ' for ' . json_encode($columns) . ' already exists as ' . $index->getName() . ' in ' . $tableName;
				}
				// An index with same columns and uniqueness but different name exists, drop it
				$message[] = 'Dropped ' . $type . ' ' . $index->getName() . ' from ' . $tableName . ' (renamed to ' . $indexName . ')';
				$table->dropIndex($index->getName());
				break;
			}
		}

		// now create the new index, either, because it did not exist at all, or
		// because the existing one(s) were dropped due to mismatch
		try {
			if ($unique) {
				$table->addUniqueIndex($columns, $hasName ? $indexName : null);
			} else {
				$table->addIndex($columns, $hasName ? $indexName : null);
			}
		} catch (IndexAlreadyExists) {
			// Catch Exception and treat the index as existing
			// Especially catches pgsql error in situations, where the prior
			// check did not detect the existing index

			// Let's add some details about the existing indices to the log
			// collect expected and actual index configurations
			$indexDump = [];
			foreach ($table->getIndexes() as $idx) {
				$indexDump[] = $idx->getName() . '[' . implode(',', $idx->getColumns()) . ']' . ($idx->isUnique() ? ' UNIQUE' : '');
			}

			// Log the exception with details about the existing indices as a warning log entry
			$this->logger->warning(
				'IndexAlreadyExists caught for {table}: expected columns {expected}, existing indices: {indices}',
				[
					'table' => $prefixedTable,
					'expected' => json_encode($columns),
					'indices' => implode(' | ', $indexDump),
				]
			);
			return ucfirst($type) . ' for ' . json_encode($columns) . ' already exists in ' . $tableName . ' (detected via exception). Skip creation.';
		}
		$message[] = 'Added ' . $type . ' ' . ($hasName ? $indexName : '(auto)') . ' for ' . json_encode($columns) . ' to ' . $tableName;

		return implode('; ', $message);
	}

	/**
	 * Create unique indices
	 * Unique indices are crucial for the correct operation of the polls app.
	 * This for they have to be updated on every update.
	 *
	 * Falls back to dropping all unique indices and recreating them on error.
	 *
	 * @return string[] logged messages
	 */
	/**
	 * @param bool $namedIndices
	 *                           false (default) — column-based detection; an existing unique index on the
	 *                           same columns is accepted regardless of its name.
	 *                           true            — enforce the names from UNIQUE_INDICES; renames existing
	 *                           indices with matching columns (used by polls:db:reset-unique-indices).
	 */
	public function createUniqueIndices(bool $namedIndices = false): array {
		$messages = [];
		$this->needsSchema();

		foreach (TableSchema::UNIQUE_INDICES as $tableName => $uniqueIndices) {
			$prefixedTable = $this->getTableName($tableName);

			if (!$this->schema->hasTable($prefixedTable)) {
				$messages[] = 'Table ' . $prefixedTable . ' does not exist, skip unique index creation';
				continue;
			}

			foreach ($uniqueIndices as $name => $definition) {
				$messages[] = $this->createIndex($tableName, $namedIndices ? $name : '', $definition['columns'], true);
			}
			$messages = array_merge($messages, $this->removeGoneUniqueIndices($tableName));
		}

		return $messages;
	}

	/**
	 * Get all unique indices, which do not exist in the database, regardless of their name
	 *
	 * @return array<string, list<string[]>> list of the columns per missing index, by unprefixed table name
	 */
	public function getMissingUniqueIndices(): array {
		$this->createSchema();
		$missing = [];

		foreach (TableSchema::UNIQUE_INDICES as $tableName => $uniqueIndices) {
			$prefixedTable = $this->getTableName($tableName);
			if (!$this->schema->hasTable($prefixedTable)) {
				continue;
			}

			$indices = $this->schema->getTable($prefixedTable)->getIndexes();
			foreach ($uniqueIndices as $definition) {
				foreach ($indices as $index) {
					if ($index->isUnique() && $this->columnsMatch($index->getUnquotedColumns(), $definition['columns'])) {
						continue 2;
					}
				}
				$missing[$tableName][] = $definition['columns'];
			}
		}

		return $missing;
	}

	/**
	 * Remove unique indices listed in TableSchema::GONE_UNIQUE_INDICES
	 *
	 * @return string[] logged messages
	 */
	private function removeGoneUniqueIndices(string $tableName): array {
		$messages = [];
		$prefixedTable = $this->getTableName($tableName);

		if (!isset(TableSchema::GONE_UNIQUE_INDICES[$tableName]) || !$this->schema->hasTable($prefixedTable)) {
			return $messages;
		}

		$table = $this->schema->getTable($prefixedTable);
		foreach (TableSchema::GONE_UNIQUE_INDICES[$tableName] as $columns) {
			foreach ($table->getIndexes() as $index) {
				if ($index->isUnique() && $this->columnsMatch($index->getUnquotedColumns(), $columns)) {
					$table->dropIndex($index->getName());
					$messages[] = 'Removed obsolete unique index ' . $index->getName() . ' from ' . $prefixedTable;
				}
			}
		}
		return $messages;
	}

	/**
	 * Remove generic indices listed in TableSchema::GONE_GENERIC_INDICES
	 *
	 * @return string[] logged messages
	 */
	private function removeGoneGenericIndices(string $tableName): array {
		$messages = [];
		$prefixedTable = $this->getTableName($tableName);

		if (!$this->schema->hasTable($prefixedTable)) {
			return $messages;
		}

		$table = $this->schema->getTable($prefixedTable);
		foreach (TableSchema::GONE_GENERIC_INDICES[$tableName] as $columns) {
			foreach ($table->getIndexes() as $index) {
				// PostgreSQL reports the names in lower case
				if (stripos($index->getName(), 'IDX_') === 0
					&& !$index->isUnique()
					&& $this->columnsMatch($index->getUnquotedColumns(), $columns)
				) {
					$table->dropIndex($index->getName());
					$messages[] = 'Removed obsolete index ' . $index->getName() . ' from ' . $prefixedTable;
				}
			}
		}
		return $messages;
	}

	/**
	 * Create all missing unique indices directly in the database
	 * Every table is migrated on its own, so a failure does not affect the indices of the other tables.
	 *
	 * @return string[] logged messages
	 */
	public function ensureUniqueIndices(): array {
		$messages = [];

		foreach ($this->getMissingUniqueIndices() as $tableName => $indices) {
			$nested = $this->connection->inTransaction();
			try {
				$this->createSchema();
				foreach ($indices as $columns) {
					$messages[] = $this->createIndex($tableName, '', $columns, true);
				}
				$this->migrateToSchema();
			} catch (Exception $e) {
				// The migrator leaves its transaction open on errors
				if (!$nested && $this->connection->inTransaction()) {
					$this->connection->rollBack();
				}
				$this->logger->error('Unique indices of table {table} could not be created', [
					'table' => $this->dbPrefix . $tableName,
					'exception' => $e,
				]);
				$messages[] = 'Failed to create unique indices for ' . $this->dbPrefix . $tableName . ': ' . $e->getMessage();
			}
		}

		// Keep the former indices, until their successors exist
		$missing = $this->getMissingUniqueIndices();
		foreach (array_keys(TableSchema::GONE_UNIQUE_INDICES) as $tableName) {
			if (!isset($missing[$tableName])) {
				$this->createSchema();
				$removed = $this->removeGoneUniqueIndices($tableName);
				if ($removed) {
					$this->migrateToSchema();
					$messages = array_merge($messages, $removed);
				}
			}
		}

		return $messages ?: ['All unique indices exist'];
	}
}
