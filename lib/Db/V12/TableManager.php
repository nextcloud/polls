<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Db\V12;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Exception;
use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollGroup;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Db\Watch;
use OCA\Polls\Exceptions\PreconditionException;
use OCA\Polls\Helper\Hash;
use OCA\Polls\Migration\V12\TableSchema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PDO;
use Psr\Log\LoggerInterface;

class TableManager extends DbManager {

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected IConfig $config,
		protected IDBConnection $connection,
		protected LoggerInterface $logger,
		private OptionMapper $optionMapper,
		private VoteMapper $voteMapper,
	) {
		parent::__construct($config, $connection, $logger);
	}

	/**
	 * Purge all tables and all data
	 *
	 * @return string[] Messages as array
	 */
	public function purgeTables(): array {
		$messages = [];
		$droppedTables = [];

		// First drop all tables that have foreign key constraints
		foreach (TableSchema::FK_INDICES as $parent => $child) {
			// drop all child tables referencing the parent table
			foreach (array_keys($child) as $table) {
				if ($this->connection->tableExists($table)) {
					$this->connection->dropTable($table);
					$droppedTables[] = $this->dbPrefix . $table;
					$messages[] = 'Dropped ' . $this->dbPrefix . $table;
				}
			}
			// drop the parent table
			if ($this->connection->tableExists($parent)) {
				$this->connection->dropTable($parent);
				$droppedTables[] = $this->dbPrefix . $parent;
				$messages[] = 'Dropped ' . $this->dbPrefix . $parent;
			}
		}

		// Then if there are any tables left, drop them
		foreach (array_keys(TableSchema::TABLES) as $tableName) {
			if ($this->connection->tableExists($tableName)) {
				$this->connection->dropTable($tableName);
				$droppedTables[] = $this->dbPrefix . $tableName;
				$messages[] = 'Dropped ' . $this->dbPrefix . $tableName;
			}
		}

		if ($droppedTables) {
			$this->logger->info('Dropped tables', $droppedTables);
		}

		// delete all migration records
		// ATTENTION: This is more or less an illegal access
		// to the migrations table which belong to the core
		$query = $this->connection->getQueryBuilder();
		$query->delete('migrations')
			->where('app = :appName')
			->setParameter('appName', Application::APP_ID)
			->executeStatement();

		$this->logger->info('Removed all migration records from {dbPrefix}migrations', ['dbPrefix' => $this->dbPrefix]);
		$messages[] = 'Removed all migration records from ' . $this->dbPrefix . 'migrations';

		// delete all app configs
		// ATTENTION: This is more or less an illegal access
		// to the migrations table which belong to the core
		$query->delete('appconfig')
			->where('appid = :appid')
			->setParameter('appid', Application::APP_ID)
			->executeStatement();

		$this->logger->info('Removed all app config records from {dbPrefix}appconfig', ['dbPrefix' => $this->dbPrefix]);
		$messages[] = 'Removed all app config records from ' . $this->dbPrefix . 'appconfig';
		$messages[] = 'Done.';
		$messages[] = '';
		$messages[] = 'Please call \'occ app:remove polls\' now!';

		return $messages;
	}

	/**
	 * Remove the watch table if it exists
	 * Used as shorthand to reset the primary key autoincrement value
	 *
	 * @return string[] Messages as array
	 */
	public function removeWatch(): array {
		$messages = [];
		$tableName = $this->dbPrefix . Watch::TABLE;

		if ($this->connection->tableExists(Watch::TABLE)) {
			$this->connection->dropTable(Watch::TABLE);
			$messages[] = 'Dropped ' . $tableName;
		}
		return $messages;
	}

	/**
	 * Create or update a table defined in TableSchema::TABLES
	 *
	 * @return string[] Messages as array
	 */
	public function createTable(string $tableName): array {
		$this->needsSchema();

		$messages = [];
		$columns = TableSchema::TABLES[$tableName];
		$uniqueIndices = TableSchema::UNIQUE_INDICES[$tableName] ?? [];
		$foreignKeyColumns = array_column(array_column(TableSchema::FK_INDICES, $tableName), 'constraintColumn');

		// Ensure the table name is prefixed correctly
		$tableName = $this->getTableName($tableName);

		if ($this->schema->hasTable($tableName)) {
			$table = $this->schema->getTable($tableName);
			$messages[] = 'Validating table ' . $table->getName();
			$tableCreated = false;
		} else {
			$table = $this->schema->createTable($tableName);
			$tableCreated = true;
			$messages[] = 'Creating table ' . $table->getName();
		}

		foreach ($columns as $columnName => $columnDefinition) {
			if ($table->hasColumn($columnName)) {
				$column = $table->getColumn($columnName);
				// Use $column->getType()->getName() instead of the static Type::lookupName():
				// since Nextcloud 35, ISchemaWrapper no longer returns a raw
				// Doctrine\DBAL\Types\Type but an OCP\DB\Schema\IColumn wrapper - getName() works on both.
				// Psalm may complain, that TypeDoesNotContainType IColumn only exists since NC35,
				// Suppress psalm messages for now.
				if ($column->getType()->getName() !== $columnDefinition['type']) {
					$messages[] = 'Migrated type of ' . $table->getName() . '[\'' . $columnName . '\'] from ' . $column->getType()->getName() . ' to ' . $columnDefinition['type'];
					/**
					 * @psalm-suppress UndefinedClass IColumn only exists since Nextcloud 35
					 * @psalm-suppress TypeDoesNotContainType IColumn only exists since Nextcloud 35
					 */
					if ($column instanceof \OCP\DB\Schema\IColumn) {
						$this->setColumnTypeOnIColumn($column, $columnDefinition['type']);
					} else {
						$this->setColumnTypeOnColumn($column, $columnDefinition['type']);
					}
				}

				// Column::setOptions() is gone since Nextcloud 35 (public API only allows typed
				// setters now). Table::modifyColumn() is unaffected and still takes an options
				// array, so it alone is enough to force the column's options to match the schema.
				$table->modifyColumn($columnName, $columnDefinition['options']);
			} else {
				$table->addColumn($columnName, $columnDefinition['type'], $columnDefinition['options']);
				$messages[] = "Added {$table->getName()}, {$columnName} ({$columnDefinition['type']})";
			}
		}

		if ($tableCreated) {
			$table->setPrimaryKey(['id']);
			// The app relies on the unique indices, so they have to be part of the schema. Repair steps and
			// postSchemaChange() are skipped on first time installations and by occ db:convert-type.
			// Existing tables have to be cleaned first and are left to IndexManager::ensureUniqueIndices()
			foreach ($uniqueIndices as $definition) {
				$table->addUniqueIndex($definition['columns'], $this->getUniqueIndexName($tableName, $definition['columns']));
			}
			// Foreign keys implicitly add an index, which is expected by occ db:schema:check. The foreign keys
			// themselves can't be part of the migration, because occ db:convert-type copies child tables first.
			foreach ($foreignKeyColumns as $column) {
				$table->addIndex([$column]);
			}
		}
		return $messages;
	}

	/**
	 * Get a name for a unique index, which is created by a migration
	 * Nextcloud 31 and 32 reject migrations with index names longer than 30 characters, but generated names can be longer.
	 * The prefixed table name is part of the hash, since index names have to be unique per database in SQLite and PostgreSQL.
	 *
	 * @param string[] $columns
	 */
	private function getUniqueIndexName(string $prefixedTableName, array $columns): string {
		return 'UNIQ_' . strtoupper(substr(md5($prefixedTableName . ':' . implode(',', $columns)), 0, 25));
	}

	/**
	 * Dedicated helper so Psalm resolves against OCP\DB\Schema\IColumn exclusively.
	 * Calling setType() directly on a variable typed as
	 * Doctrine\DBAL\Schema\Column|OCP\DB\Schema\IColumn makes Psalm consider a
	 * hypothetical Column&IColumn hybrid (Column is not final), which it then
	 * rejects against both signatures. A strictly-typed parameter sidesteps that.
	 *
	 * @psalm-suppress UndefinedClass IColumn only exists since Nextcloud 35
	 */
	private function setColumnTypeOnIColumn(\OCP\DB\Schema\IColumn $column, string $type): void {
		$column->setType($type);
	}

	/** @see self::setColumnTypeOnIColumn() */
	private function setColumnTypeOnColumn(\Doctrine\DBAL\Schema\Column $column, string $type): void {
		$column->setType(Type::getType($type));
	}

	/**
	 * Create all tables defined in TableSchema::TABLES
	 *
	 * @return string[] Messages as array
	 */
	public function createTables(): array {
		$this->needsSchema();
		$messages = [];

		foreach (array_keys(TableSchema::TABLES) as $tableName) {
			$messages = array_merge($messages, $this->createTable($tableName));
		}
		return $messages;
	}

	/**
	 * Remove obsolete tables if they still exist
	 *
	 * @return string[] Messages as array
	 */
	public function removeObsoleteTables(): array {
		$dropped = false;
		$messages = [];

		foreach (TableSchema::GONE_TABLES as $tableName) {
			if ($this->connection->tableExists($tableName)) {
				$dropped = true;
				$this->connection->dropTable($tableName);
				$messages[] = 'Dropped ' . $this->dbPrefix . $tableName;
			}
		}

		if (!$dropped) {
			$messages[] = 'No orphaned tables found';
		}
		return $messages;
	}

	/**
	 * Remove obsolete columns if they still exist
	 *
	 * @return string[] Messages as array
	 */
	public function removeObsoleteColumns(): array {
		$messages = [];
		$dropped = false;

		foreach (TableSchema::GONE_COLUMNS as $tableName => $columns) {
			$prefixedTableName = $this->dbPrefix . $tableName;
			if (!$this->schema->hasTable($prefixedTableName)) {
				continue;
			}

			$table = $this->schema->getTable($prefixedTableName);

			foreach ($columns as $columnName) {
				if ($table->hasColumn($columnName)) {
					$dropped = true;
					$table->dropColumn($columnName);
					$messages[] = 'Dropped ' . $columnName . ' from ' . $prefixedTableName;
				}
			}
		}

		if (!$dropped) {
			$messages[] = 'No orphaned columns found';
		}

		return $messages;
	}

	/**
	 * delete all orphaned entries by selecting all rows
	 * those poll_ids are not present in the polls table
	 *
	 * Because we allowed nullish poll_ids between version 8.0.0 and 8.1.0,
	 * we also delete all entries with a nullish poll_id.
	 *
	 * This method is used to clean up orphaned entries in the database and
	 * is used by the occ command `occ polls:db:rebuild and while updating
	 *
	 * @return string[] Messages as array
	 */
	public function removeOrphaned(): array {
		$orphanedCount = [];

		// collects all pollIds
		$subqueryPolls = $this->connection->getQueryBuilder();
		$subqueryPolls->selectDistinct('id')->from(Poll::TABLE);

		// collects all groupIds
		$subqueryGroups = $this->connection->getQueryBuilder();
		$subqueryGroups->selectDistinct('id')->from(PollGroup::TABLE);

		// delete all orphaned entries without a corresponding poll (poll_id is NULL or not in the polls table)
		foreach (TableSchema::FK_INDICES as $children) {
			foreach (array_keys($children) as $tableName) {
				$query = $this->connection->getQueryBuilder();
				$query->delete($tableName)
					->where(
						$query->expr()->orX(
							$query->expr()->notIn('poll_id', $query->createFunction($subqueryPolls->getSQL()), IQueryBuilder::PARAM_INT_ARRAY),
							$query->expr()->isNull('poll_id')
						)
					);
				$executed = $query->executeStatement();
				if (isset($orphanedCount[$tableName])) {
					$orphanedCount[$tableName] += $executed;
				} else {
					$orphanedCount[$tableName] = $executed;
				}
			}
		}

		// delete all orphaned shares without corresponding poll group and poll (group_id and poll_id are NULL or not in the polls or poll groups table)
		$query = $this->connection->getQueryBuilder();
		$query->delete(Share::TABLE)
			->where(
				$query->expr()->orX(
					$query->expr()->notIn('poll_id', $query->createFunction($subqueryPolls->getSQL()), IQueryBuilder::PARAM_INT_ARRAY),
					$query->expr()->isNull('poll_id')
				)
			);
		$query->andWhere(
			$query->expr()->orX(
				$query->expr()->notIn('group_id', $query->createFunction($subqueryGroups->getSQL()), IQueryBuilder::PARAM_INT_ARRAY),
				$query->expr()->isNull('group_id')
			)
		);
		$orphanedCount[Share::TABLE] = $query->executeStatement();

		// delete all orphaned entries from the poll-group-relation (group_id or poll_id are NULL or not in the polls or poll groups table)
		$query = $this->connection->getQueryBuilder();
		$query->delete(PollGroup::RELATION_TABLE)
			->where(
				$query->expr()->orX(
					$query->expr()->notIn('poll_id', $query->createFunction($subqueryPolls->getSQL()), IQueryBuilder::PARAM_INT_ARRAY),
					$query->expr()->isNull('poll_id')
				)
			);
		$query->orWhere(
			$query->expr()->orX(
				$query->expr()->notIn('group_id', $query->createFunction($subqueryGroups->getSQL()), IQueryBuilder::PARAM_INT_ARRAY),
				$query->expr()->isNull('group_id')
			)
		);
		$orphanedCount[PollGroup::RELATION_TABLE] = $query->executeStatement();

		// finally delete all polls with id === null
		$query = $this->connection->getQueryBuilder();
		$query->delete(Poll::TABLE)
			->where($query->expr()->isNull('id'));
		$orphanedCount[Poll::TABLE] = $query->executeStatement();

		$messages = [];
		foreach ($orphanedCount as $tableName => $count) {
			if ($count > 0) {
				$this->logger->info(
					'Removed {count} orphaned record(s) from {tableName}',
					['count' => $count, 'tableName' => $this->dbPrefix . $tableName]
				);
				$messages[] = 'Removed ' . $count . ' orphaned record(s) from ' . $this->dbPrefix . $tableName;
			} else {
				$messages[] = 'No orphaned records found in ' . $this->dbPrefix . $tableName;
			}
		}

		return $messages;
	}

	/**
	 * Delete all duplicate entries in all tables based on the unique indices defined in TableSchema::UNIQUE_INDICES
	 *
	 * @return string[] Messages as array
	 */
	public function deleteAllDuplicates(?IOutput $output = null): array {
		$messages = [];
		// Rely on the actual state of the database, to be sure about the existing unique indices
		$liveSchema = $this->connection->createSchema();

		foreach (TableSchema::UNIQUE_INDICES as $tableName => $uniqueIndices) {
			foreach ($uniqueIndices as $definition) {

				// delete all duplicates based on the unique index definition
				$count = $this->deleteDuplicates($liveSchema, $tableName, $definition['columns']);

				if ($count) {
					$messages[] = 'Removed ' . $count . ' duplicate records from ' . $this->dbPrefix . $tableName;
					$this->logger->info(end($messages));
				}

				if ($output && $count) {
					$output->info(end($messages));
				}
			}
		}
		return $messages;
	}

	/**
	 * Delete entries per timestamp
	 *
	 * @return string Message
	 */
	public function tidyWatchTable(int $offset): string {
		$query = $this->connection->getQueryBuilder();
		$query->delete(Watch::TABLE)
			->where(
				$query->expr()->lt('updated', $query->createNamedParameter($offset))
			);
		$count = $query->executeStatement();

		if ($count > 0) {
			$this->logger->info('Removed {number} old watch records', ['number' => $count, 'db' => $this->dbPrefix . Watch::TABLE]);
			return 'Removed ' . $count . ' old watch records';
		}

		$this->logger->info('Watch table is clean');
		return 'Watch table is clean';
	}

	/**
	 * @param string[] $columns
	 */
	private function hasUniqueIndex(Table $table, array $columns): bool {
		sort($columns);
		foreach ($table->getIndexes() as $index) {
			$indexColumns = $index->getUnquotedColumns();
			sort($indexColumns);
			if ($index->isUnique() && $indexColumns === $columns) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete duplicate entries in $table based on $columns
	 * Keep the entry with the highest id
	 *
	 * @param string $table
	 * @param array $columns
	 * @return int number of deleted entries
	 */
	private function deleteDuplicates(Schema $liveSchema, string $table, array $columns):int {
		if (!$liveSchema->hasTable($this->dbPrefix . $table)) {
			return 0;
		}
		$liveTable = $liveSchema->getTable($this->dbPrefix . $table);
		$hasUniqueIndex = $this->hasUniqueIndex($liveTable, $columns);

		$qb = $this->connection->getQueryBuilder();
		$partition = [];
		$unsetConditions = [];

		foreach ($columns as $column) {
			if (!$liveTable->hasColumn($column)) {
				$this->logger->warning('Column {column} does not exist in table {table} - cannot check for duplicates based on this column', ['column' => $column, 'table' => $this->dbPrefix . $table]);
				return 0;
			}

			// Quote column names to avoid conflicts with reserved keywords
			// like 'table' used as a column name in oc_polls_watch.
			$columnName = $qb->getColumnName($column);

			// NULL-safe comparison: a UNIQUE index never catches "duplicate" NULLs on
			// its own. Where the schema declares a default, NULL and that default
			// represent the same "unset" state (e.g. a nullish and an already
			// normalized poll_id/group_id = 0 are the same logical value), so compare
			// through the declared default via COALESCE. Without a known default,
			// two NULLs are equal, since PARTITION BY puts them into the same partition.
			$default = TableSchema::TABLES[$table][$column]['options']['default'] ?? null;
			$isNullable = !$liveTable->getColumn($column)->getNotnull();
			if ($isNullable) {
				$unsetConditions[] = $columnName . ' IS NULL';
			}
			if ($default !== null) {
				$defaultType = is_int($default) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
				$defaultParameter = $qb->createNamedParameter($default, $defaultType);
				if ($isNullable) {
					$unsetConditions[] = $columnName . ' = ' . $defaultParameter;
				}
				$columnName = 'COALESCE(' . $columnName . ', ' . $defaultParameter . ')';
			}
			$partition[] = $columnName;
		}

		if ($hasUniqueIndex && $unsetConditions === []) {
			// The database already prevents duplicates
			return 0;
		}

		// Number the records of each set of duplicates, starting with the newest one, which is kept.
		// This needs one pass only, a self join would grow quadratically with the table size,
		// because the unique index is missing exactly when there are duplicates.
		$numbered = $this->connection->getQueryBuilder();
		$numbered->select('id')
			->selectAlias($numbered->createFunction('ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', $partition) . ' ORDER BY ' . $numbered->getColumnName('id') . ' DESC)'), 'row_num')
			->from($table);

		if ($hasUniqueIndex) {
			// Only NULL values bypass the unique index, so all possible duplicates have an unset column
			$numbered->where($numbered->createFunction('(' . implode(' OR ', $unsetConditions) . ')'));
		}

		$qb->select('d.id')
			->from($qb->createFunction('(' . $numbered->getSQL() . ')'), 'd')
			->where($qb->expr()->gt('d.row_num', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$duplicates = $result->fetchAll(PDO::FETCH_COLUMN);
		$result->closeCursor();

		// databases limit the number of parameters per query
		foreach (array_chunk($duplicates, 1000) as $ids) {
			$delete = $this->connection->getQueryBuilder();
			$delete->delete($table)
				->where($delete->expr()->in('id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		return count($duplicates);
	}

	/**
	 * Tidy migrations table and remove obsolete migration entries.
	 *
	 * @return string[] Messages as array
	 */
	public function removeObsoleteMigrations(): array {
		$messages = [];
		$query = $this->connection->getQueryBuilder();
		$messages[] = 'tidy migration entries';
		foreach (TableSchema::GONE_MIGRATIONS as $version) {
			$query->delete('migrations')
				->where('app = :appName')
				->andWhere('version = :version')
				->setParameter('appName', Application::APP_ID)
				->setParameter('version', $version)
				->executeStatement();
		}
		return $messages;
	}

	/**
	 * Fix all votes with option text not matching the option text in the options table
	 * Precondition: The options table has to have a duration column
	 * This method is used to fix votes which were cast while the option text was changing
	 * because of a duration change.
	 *
	 * This method is used by the occ command `occ polls:db:rebuild` and while updating
	 */
	public function fixVotes(): void {
		if (!$this->schema->hasTable($this->dbPrefix . OptionMapper::TABLE)) {
			return;
		}

		$table = $this->schema->getTable($this->dbPrefix . OptionMapper::TABLE);

		if (!$table->hasColumn('duration')) {
			return;
		}

		$foundOptions = $this->optionMapper->findOptionsWithDuration();
		foreach ($foundOptions as $option) {
			$this->voteMapper->fixVoteOptionText(
				$option->getPollId(),
				$option->getId(),
				$option->getPollOptionTextStart(),
				$option->getPollOptionText(),
			);
		}
	}

	/**
	 * Fix all shares with nullish group_id or poll_id
	 * Precondition have to be checked before
	 *
	 * @return string[] Messages as array
	 */
	public function fixNullishShares(): array {
		$messages = [];

		try {
			$tableName = Share::TABLE;
			$affectedColumns = ['group_id', 'poll_id'];
			$this->checkPrecondition($tableName, $affectedColumns);

			// set all nullish group_id and poll_id to 0
			foreach ($affectedColumns as $affectedColumn) {
				$count = $this->migrateNullishColumnToZero($tableName, $affectedColumn);

				if ($count > 0) {
					$messages[] = 'Updated ' . $count . ' shares with nullish ' . $affectedColumn . ' to 0';
				}
			}

		} catch (PreconditionException $e) {
			$messages[] = $e->getMessage() . ' - aborted fix nullish shares';
			return $messages;
		}

		if (empty($messages)) {
			$messages[] = 'All shares are valid';
		}

		return $messages;
	}

	/**
	 * Remove all shares of poll groups without a user
	 * They were created by version 9.3.0, do not grant access to anybody,
	 * but break the share list of the poll group
	 *
	 * @return string[] Messages as array
	 */
	public function removeInvalidPollGroupShares(): array {
		$query = $this->connection->getQueryBuilder();
		$query->delete(Share::TABLE)
			->where($query->expr()->gt('group_id', $query->expr()->literal(0, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('poll_id', $query->expr()->literal(0, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->emptyString('user_id'));
		$count = $query->executeStatement();

		if ($count > 0) {
			return ['Removed ' . $count . ' poll group share(s) without a user'];
		}
		return ['All poll group shares are valid'];
	}

	/**
	 * Fix all poll group relations with nullish group_id or poll_id
	 * Precondition have to be checked before
	 *
	 * @return string[] Messages as array
	 */
	public function fixNullishPollGroupRelations(): array {
		$messages = [];

		try {
			$tableName = PollGroup::RELATION_TABLE;
			$affectedColumns = ['group_id', 'poll_id'];
			$this->checkPrecondition($tableName, $affectedColumns);

			$countAll = 0;
			// set all nullish group_id and poll_id to 0
			foreach ($affectedColumns as $affectedColumn) {
				$updateCount = $this->migrateNullishColumnToZero($tableName, $affectedColumn);

				if ($updateCount > 0) {
					$countAll += $updateCount;
					$messages[] = 'Updated ' . $updateCount . ' pollgroup relations and set ' . $affectedColumn . ' to 0 for nullish values';
				}
			}

		} catch (PreconditionException $e) {
			$messages[] = $e->getMessage() . ' - aborted fix nullish poll group relations';
			return $messages;
		}

		if ($countAll === 0) {
			$messages[] = 'All poll group relations are valid';
		}

		return $messages;
	}

	/**
	 * Migrate all nullish values in $columnName of $tableName to 0
	 *
	 * @param string $tableName Unprefixed tablename
	 * @param string $columnName Column name to update
	 *
	 * @return int number of updated entries
	 */
	private function migrateNullishColumnToZero(string $tableName, string $columnName): int {
		$query = $this->connection->getQueryBuilder();
		$query->update($tableName)
			->set($columnName, $query->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($query->expr()->isNull($columnName));

		$count = $query->executeStatement();
		return $count;
	}

	/**
	 * Set last interaction to current timestamp for all polls
	 * where last interaction is 0
	 *
	 * @param int|null $timestamp
	 * @return string
	 */
	public function setLastInteraction(?int $timestamp = null): string {
		$timestamp = $timestamp ?? time();
		$query = $this->connection->getQueryBuilder();

		$query->update(Poll::TABLE)
			->set('last_interaction', $query->createNamedParameter($timestamp))
			->where($query->expr()->eq('last_interaction', $query->expr()->literal(0, IQueryBuilder::PARAM_INT)));
		$count = $query->executeStatement();

		if ($count > 0) {
			$this->logger->info('Updated {number} polls in {db} and set last_interaction to current timestamp {timestamp}', ['number' => $count, 'db' => $this->dbPrefix . PollMapper::TABLE, 'timestamp' => $timestamp]);
			return 'Updated last interaction in ' . $count . ' polls';
		}

		$this->logger->info('No polls needed to get updated with last interaction info');
		return 'Last interaction all set';
	}

	/**
	 * Update all option and vote hashes
	 * Ensures the preconditions are met
	 *
	 * @return string[] Messages as array
	 */
	public function updateHashes(): array {
		// Do not catch any exceptions but let any operation break to ensure hash updates can be performed
		// Otherwise data loss of votes can occur
		$this->checkPrecondition(OptionMapper::TABLE, ['poll_id', 'poll_option_text', 'poll_option_hash']);
		$this->checkPrecondition(VoteMapper::TABLE, ['poll_id', 'vote_option_text', 'vote_option_hash']);

		$messages = $this->updateOptionHashes();
		$messages = array_merge($messages, $this->updateVoteHashes());
		return $messages;
	}

	/**
	 * Update all vote hashes
	 * Precondition have to be checked before
	 *
	 * @return string[] Messages as array
	 */
	private function updateVoteHashes(): array {
		$messages = [];

		$tableName = VoteMapper::TABLE;
		$prefixedTableName = $this->dbPrefix . $tableName;

		$count = 0;
		$updated = 0;

		foreach ($this->voteMapper->getAll(includeNull: true) as $vote) {
			try {
				// if the hash of the vote differs from calculated hash update the vote hash
				if ($vote->getVoteOptionHashInDB() !== Hash::getOptionHash($vote->getPollId(), $vote->getVoteOptionText())) {
					$messages[] = 'update voteId ' . $vote->getId()
						. ' hash:  ' . $vote->getVoteOptionHashInDB()
						. ':' . Hash::getOptionHash($vote->getPollId(), $vote->getVoteOptionText())
						. '\'' . $vote->getVoteOptionText() . '\'';

					$vote->setVoteOptionHash(Hash::getOptionHash($vote->getPollId(), $vote->getVoteOptionText()));
					$vote = $this->voteMapper->update($vote);

					$updated++;
				}

				$count++;

			} catch (Exception $e) {
				$messages[] = 'Skip hash update - Error updating option hash for voteId ' . $vote->getId();
				$this->logger->error('Error updating option hash for voteId {id}', [
					'id' => $vote->getId(),
					'message' => $e->getMessage()
				]);
			}
		}

		if ($updated === 0) {
			$this->logger->info('Verified {count} vote hashes in {db}', [
				'count' => $count,
				'db' => $prefixedTableName
			]);
			$messages[] = 'No vote hashes to update';

		} else {
			$this->logger->info('Updated {updated} hashes of {count} votes in {db}', [
				'updated' => $updated,
				'count' => $count,
				'db' => $prefixedTableName
			]);
			$messages[] = 'Updated ' . $updated . ' vote hashes';

		}

		return $messages;
	}

	/**
	 * Update all option hashes
	 * Precondition have to be checked before
	 *
	 * @return string[] Messages as array
	 */
	private function updateOptionHashes(): array {
		$messages = [];

		$tableName = OptionMapper::TABLE;
		$prefixedTableName = $this->dbPrefix . $tableName;

		$count = 0;
		$updated = 0;

		foreach ($this->optionMapper->getAll(includeNull: true) as $option) {
			try {
				// if the option's hash differs from $actualHash update the option
				if ($option->getPollOptionHashInDB() !== Hash::getOptionHash($option->getPollId(), $option->getPollOptionText())) {

					$messages[] = 'update optionId ' . $option->getId()
						. ' hash:  ' . $option->getPollOptionHashInDB()
						. ':' . Hash::getOptionHash($option->getPollId(), $option->getPollOptionText())
						. '\'' . $option->getPollOptionText() . '\'';

					$option->setText($option->getPollOptionText());
					$option = $this->optionMapper->update($option);

					$updated++;
				}

				$count++;

			} catch (Exception $e) {
				$messages[] = 'Skip hash update - Error updating option hash for optionId ' . $option->getId();
				$this->logger->error('Error updating option hash for optionId {id}', ['id' => $option->getId(), 'message' => $e->getMessage()]);
			}
		}

		if ($updated === 0) {
			$this->logger->info('Verified {count} option hashes in {db}', [
				'count' => $count,
				'db' => $prefixedTableName
			]);
			$messages[] = 'No option hashes to update';

		} else {
			$this->logger->info('Updated {updated} hashes of {count} options in {db}', [
				'updated' => $updated,
				'count' => $count,
				'db' => $prefixedTableName
			]);
			$messages[] = 'Updated ' . $updated . ' option hashes';

		}

		return $messages;
	}

	/**
	 * Migrate all share labels to display_name
	 *
	 * @return string[] Messages as array
	 *
	 */
	public function migrateShareLabels(): array {
		$messages = [];

		$tableName = Share::TABLE;
		$affectedColumn = 'label';

		try {
			$this->checkPrecondition($tableName, $affectedColumn);
		} catch (PreconditionException $e) {
			$messages[] = $e->getMessage() . ' - aborted migrating labels';
			return $messages;
		}

		$prefixedTableName = $this->dbPrefix . $tableName;
		$qb = $this->connection->getQueryBuilder();

		$qb->update($tableName)
			->set('display_name', $affectedColumn)
			->where($qb->expr()->eq($prefixedTableName . '.' . 'type', $qb->expr()->literal(Share::TYPE_PUBLIC)))
			->andWhere($qb->expr()->isNotNull($prefixedTableName . '.' . $affectedColumn))
			->andWhere($qb->expr()->neq($prefixedTableName . '.' . $affectedColumn, $qb->expr()->literal('')));
		$updated = $qb->executeStatement();

		if ($updated === 0) {
			$this->logger->info('Verified all share labels in {db}', [
				'db' => $prefixedTableName
			]);
			$messages[] = 'No share labels to update';

		} else {
			$this->logger->info('Updated {updated} share labels in {db}', [
				'updated' => $updated,
				'db' => $prefixedTableName
			]);
			$messages[] = 'Updated ' . $updated . ' labels';
		}

		return $messages;
	}

	/**
	 * Migrate all polls with access 'public' to access 'open'
	 *
	 * @return string[] Messages as array
	 *
	 */
	public function migratePublicToOpen(): array {
		$messages = [];

		$tableName = Poll::TABLE;
		$affectedColumn = 'access';
		$prefixedTableName = $this->dbPrefix . $tableName;

		try {
			$this->checkPrecondition($tableName, $affectedColumn);
		} catch (PreconditionException $e) {
			$messages[] = $e->getMessage() . ' - aborted migrating public to open';
			return $messages;
		}

		$qb = $this->connection->getQueryBuilder();

		$qb->update($tableName)
			->set('access', $qb->expr()->literal(Poll::ACCESS_OPEN))
			->where($qb->expr()->eq($prefixedTableName . '.' . $affectedColumn, $qb->expr()->literal('public')));
		$updated = $qb->executeStatement();

		if ($updated === 0) {
			$this->logger->info('Verified poll access to be \'open\' instead of \'public\' in {db}', [
				'db' => $prefixedTableName
			]);
			$messages[] = 'No poll access values to update';

		} else {
			$this->logger->info('Updated {updated} access values in {db}', [
				'updated' => $updated,
				'db' => $prefixedTableName
			]);
			$messages[] = 'Updated ' . $updated . ' poll access value';

		}

		return $messages;
	}
}
