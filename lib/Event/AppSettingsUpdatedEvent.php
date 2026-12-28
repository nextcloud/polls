<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCP\EventDispatcher\Event;

/**
 * An administrator changed the app settings or a deleted group was removed from them
 */
class AppSettingsUpdatedEvent extends Event {
	/**
	 * @param list<string> $changedKeys keys of the changed settings
	 * @param string $removedGroup id of the deleted group, if it caused the change
	 */
	public function __construct(
		private array $changedKeys,
		private string $removedGroup = '',
	) {
		parent::__construct();
	}

	/**
	 * @return list<string>
	 */
	public function getChangedKeys(): array {
		return $this->changedKeys;
	}

	public function getRemovedGroup(): string {
		return $this->removedGroup;
	}
}
