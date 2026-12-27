<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Event\CommentEvent;

/**
 * @psalm-suppress UnusedClass
 */
class CommentSetting extends ActivitySetting {
	public function getIdentifier(): string {
		return CommentEvent::ACTIVITY_TYPE;
	}

	public function getName(): string {
		return $this->l10n->t('Someone <strong>commented</strong> on one of your polls');
	}
}
