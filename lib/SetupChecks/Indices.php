<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\SetupChecks;

use OCA\Polls\Db\V12\IndexManager;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Warn admins about missing unique indices and foreign keys, since errors in repair steps are only logged
 * and foreign keys are not added by updates, because this can take a long time in large tables
 */
class Indices implements ISetupCheck {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IL10N $l10n,
		private IndexManager $indexManager,
	) {
	}

	public function getCategory(): string {
		return 'database';
	}

	public function getName(): string {
		return $this->l10n->t('Indices and foreign keys of the Polls app');
	}

	public function run(): SetupResult {
		$tables = array_keys($this->indexManager->getMissingUniqueIndices());
		if ($tables !== []) {
			return SetupResult::error($this->l10n->t(
				'The Polls app relies on unique indices, which are missing in these tables: %s. Run the command "occ polls:index:create" to add them.',
				[implode(', ', $tables)],
			));
		}

		$tables = array_keys($this->indexManager->getMissingForeignKeys());
		if ($tables !== []) {
			return SetupResult::warning($this->l10n->t(
				'Foreign keys are missing in these tables of the Polls app: %s. Without them, data of deleted polls is not removed completely. Run the command "occ polls:index:create" to add them. This can take a while in large tables.',
				[implode(', ', $tables)],
			));
		}

		return SetupResult::success();
	}
}
