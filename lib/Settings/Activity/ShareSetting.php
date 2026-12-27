<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Event\ShareEvent;

/**
 * @psalm-suppress UnusedClass
 */
class ShareSetting extends ActivitySetting {
	public function getIdentifier(): string {
		return ShareEvent::ACTIVITY_TYPE;
	}

	public function getName(): string {
		return $this->l10n->t('Someone <strong>registered</strong> for one of your polls or a <strong>share</strong> was changed');
	}
}
