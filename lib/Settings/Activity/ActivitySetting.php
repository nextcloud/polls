<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Model\Settings\AppSettings;
use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/**
 * Base for the activity settings of polls
 * The identifier has to match the type of the activities, see BaseEvent::getActivityType()
 */
abstract class ActivitySetting extends ActivitySettings {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected IL10N $l10n,
		private AppSettings $appSettings,
	) {
	}

	public function getGroupIdentifier(): string {
		return 'polls';
	}

	public function getGroupName(): string {
		return $this->l10n->t('Polls');
	}

	public function getPriority(): int {
		return 90;
	}

	/**
	 * Settings, which can't be changed, are hidden. So avoid useless settings, if polls does not create activities
	 */
	public function canChangeMail(): bool {
		return $this->appSettings->getUseActivity();
	}

	public function canChangeNotification(): bool {
		return $this->appSettings->getUseActivity();
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}

	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}
