<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Schema;
use OCA\Polls\Db\V12\TableManager;
use OCA\Polls\Migration\V12\TableSchema;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Migrations only create the tables on a first time installation,
 * indices and foreign keys rely on the install repair step in info.xml.
 * If this fails on an existing instance, run occ polls:index:create
 */
class InstallTest extends TestCase {
	private string $prefix;

	protected function setUp(): void {
		parent::setUp();
		$this->prefix = Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
	}

	public function testIndicesExist(): void {
		$schema = Server::get(IDBConnection::class)->createSchema();
		$missing = [];

		foreach ([[TableSchema::UNIQUE_INDICES, true], [TableSchema::OPTIONAL_INDICES, false]] as [$tables, $unique]) {
			foreach ($tables as $table => $indices) {
				$existing = [];
				foreach ($schema->getTable($this->prefix . $table)->getIndexes() as $index) {
					if ($index->isUnique() === $unique) {
						$existing[] = $this->normalize($index->getUnquotedColumns());
					}
				}
				foreach ($indices as $name => $definition) {
					if (!in_array($this->normalize($definition['columns']), $existing, true)) {
						$missing[] = $table . '.' . $name;
					}
				}
			}
		}

		$this->assertSame([], $missing);
	}

	/**
	 * Nextcloud 31 and 32 reject migrations with longer index names
	 */
	public function testIndexNamesOfNewTables(): void {
		$schema = new Schema();
		$tableManager = Server::get(TableManager::class);
		$tableManager->setSchema($schema);
		$tableManager->createTables();

		$names = [];
		$foreignKeyIndices = 0;
		foreach ($schema->getTables() as $table) {
			// occ db:convert-type copies child tables first
			$this->assertSame([], $table->getForeignKeys());
			foreach ($table->getIndexes() as $index) {
				if (!$index->isPrimary()) {
					$names[] = $index->getName();
					$foreignKeyIndices += $index->isUnique() ? 0 : 1;
					$this->assertLessThanOrEqual(30, strlen($index->getName()), $index->getName());
				}
			}
		}

		$this->assertSame(array_sum(array_map('count', TableSchema::FK_INDICES)), $foreignKeyIndices);
		$this->assertCount(array_sum(array_map('count', TableSchema::UNIQUE_INDICES)) + $foreignKeyIndices, $names);
		$this->assertSame($names, array_unique($names));
	}

	public function testForeignKeysExist(): void {
		$schema = Server::get(IDBConnection::class)->createSchema();
		$missing = [];

		foreach (TableSchema::FK_INDICES as $parent => $children) {
			foreach ($children as $table => $definition) {
				$existing = false;
				foreach ($schema->getTable($this->prefix . $table)->getForeignKeys() as $foreignKey) {
					$existing = $existing || ($foreignKey->getForeignTableName() === $this->prefix . $parent
						&& $foreignKey->getLocalColumns() === [$definition['constraintColumn']]);
				}
				if (!$existing) {
					$missing[] = $table . '.' . $definition['constraintColumn'] . ' -> ' . $parent;
				}
			}
		}

		$this->assertSame([], $missing);
	}

	private function normalize(array $columns): array {
		sort($columns);
		return $columns;
	}
}
