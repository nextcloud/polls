<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

/**
 * Invitations are sent by polls itself and never published as activity, otherwise the
 * activity app would send an additional mail. So this setting does not depend on the usage of activities.
 */
class InvitationSetting extends ActivitySetting {
	public const IDENTIFIER = 'polls_invitation';

	public function getIdentifier(): string {
		return self::IDENTIFIER;
	}

	public function getName(): string {
		return $this->l10n->t('You have been <strong>invited</strong> to a poll');
	}

	/**
	 * List invitations before the other settings of polls
	 */
	public function getPriority(): int {
		return parent::getPriority() - 1;
	}

	/**
	 * Invitation mails are always sent
	 */
	public function canChangeMail(): bool {
		return false;
	}

	public function isDefaultEnabledMail(): bool {
		return true;
	}

	public function canChangeNotification(): bool {
		return true;
	}

	public function isDefaultEnabledNotification(): bool {
		return true;
	}
}
