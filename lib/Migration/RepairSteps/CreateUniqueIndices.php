<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Migration\RepairSteps;

use OCA\Polls\Db\V12\IndexManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class CreateUniqueIndices implements IRepairStep {
	public function __construct(
		private IndexManager $indexManager,
	) {
	}

	public function getName() {
		return 'Polls - Create all unique indices';
	}

	public function run(IOutput $output): void {
		foreach ($this->indexManager->ensureUniqueIndices() as $message) {
			$output->info('Polls - ' . $message);
		}

		foreach (array_keys($this->indexManager->getMissingUniqueIndices()) as $tableName) {
			$output->warning('Polls - Unique indices are missing in table ' . $tableName . '. Run \'occ polls:index:create\'');
		}
	}
}
