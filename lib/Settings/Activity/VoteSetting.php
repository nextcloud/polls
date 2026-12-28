<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Event\VoteEvent;

/**
 * @psalm-suppress UnusedClass
 */
class VoteSetting extends ActivitySetting {
	public function getIdentifier(): string {
		return VoteEvent::ACTIVITY_TYPE;
	}

	public function getName(): string {
		return $this->l10n->t('Someone <strong>voted</strong> in one of your polls');
	}
}
