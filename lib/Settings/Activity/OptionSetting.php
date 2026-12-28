<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Settings\Activity;

use OCA\Polls\Event\OptionEvent;

/**
 * @psalm-suppress UnusedClass
 */
class OptionSetting extends ActivitySetting {
	public function getIdentifier(): string {
		return OptionEvent::ACTIVITY_TYPE;
	}

	public function getName(): string {
		return $this->l10n->t('An <strong>option</strong> was added or changed in one of your polls');
	}
}
