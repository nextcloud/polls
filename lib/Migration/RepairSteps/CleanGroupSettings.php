<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Migration\RepairSteps;

use OCA\Polls\Cron\CleanGroupSettingsJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Group backends of other apps (i.e. LDAP) are not loaded in maintenance mode and
 * their groups would be treated as deleted. So the cleanup is left to a background job.
 */
class CleanGroupSettings implements IRepairStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	public function getName() {
		return 'Polls - Schedule removal of deleted groups from app settings';
	}

	public function run(IOutput $output): void {
		$this->jobList->add(CleanGroupSettingsJob::class);
	}
}
