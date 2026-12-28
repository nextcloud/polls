<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Cron;

use OCA\Polls\AppConstants;
use OCA\Polls\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\ISession;

/**
 * Remove groups, which were deleted in the past, from the app settings
 *
 * @psalm-api
 */
class CleanGroupSettingsJob extends QueuedJob {
	public function __construct(
		protected ITimeFactory $time,
		private SettingsService $settingsService,
		private ISession $session,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument
	 * @return void
	 */
	protected function run($argument) {
		$this->session->set(AppConstants::SESSION_KEY_CRON_JOB, true);
		$this->settingsService->removeMissingGroups();
		$this->session->remove(AppConstants::SESSION_KEY_CRON_JOB);
	}
}
