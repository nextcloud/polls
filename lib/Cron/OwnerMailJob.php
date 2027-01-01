<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Cron;

use OCA\Polls\AppConstants;
use OCA\Polls\Service\MailService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\ISession;

/**
 * Inform somebody by mail, that the own poll was deleted or has a new owner
 */
class OwnerMailJob extends QueuedJob {
	/**
	 * @psalm-api
	 */
	public function __construct(
		private MailService $mailService,
		protected ITimeFactory $time,
		private ISession $session,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument Parameters of the notification
	 * @return void
	 */
	protected function run($argument) {
		$this->session->set(AppConstants::SESSION_KEY_CRON_JOB, true);
		$this->mailService->sendOwnerMail($argument);
		$this->session->remove(AppConstants::SESSION_KEY_CRON_JOB);
	}
}
