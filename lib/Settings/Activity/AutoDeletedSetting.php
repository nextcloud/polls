<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2027 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Event\PollAutoDeletedEvent;

/**
 * The deletion can't be undone, so the owner can choose to be informed, even if polls does not
 * create other activities. Mails are enabled by default, because the activity app collects them.
 *
 * @psalm-suppress UnusedClass
 */
class AutoDeletedSetting extends ActivitySetting {
	public function getIdentifier(): string {
		return PollAutoDeletedEvent::ACTIVITY_TYPE;
	}

	public function getName(): string {
		return $this->l10n->t('One of your archived polls was <strong>deleted automatically</strong>');
	}

	public function canChangeMail(): bool {
		return true;
	}

	public function isDefaultEnabledMail(): bool {
		return true;
	}

	public function canChangeNotification(): bool {
		return true;
	}
}
