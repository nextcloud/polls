<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCP\EventDispatcher\Event;

/**
 * An administrator changed the app settings
 */
class AppSettingsUpdatedEvent extends Event {
	/**
	 * @param list<string> $changedKeys keys of the changed settings
	 */
	public function __construct(
		private array $changedKeys,
	) {
		parent::__construct();
	}

	/**
	 * @return list<string>
	 */
	public function getChangedKeys(): array {
		return $this->changedKeys;
	}
}
