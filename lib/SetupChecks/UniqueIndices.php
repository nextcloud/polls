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
 * Warn admins about missing unique indices, since errors in repair steps are only logged
 */
class UniqueIndices implements ISetupCheck {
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
		return $this->l10n->t('Unique indices of the Polls app');
	}

	public function run(): SetupResult {
		$tables = array_keys($this->indexManager->getMissingUniqueIndices());
		if ($tables === []) {
			return SetupResult::success();
		}
		return SetupResult::error($this->l10n->t(
			'The Polls app relies on unique indices, which are missing in these tables: %s. Run the command "occ polls:index:create" to add them.',
			[implode(', ', $tables)],
		));
	}
}
