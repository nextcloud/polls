<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\AuditLog;

use OCP\EventDispatcher\IEventDispatcher;

/**
 * Writes entries to the audit log
 * The listeners define, which events are logged. See BaseListener::addAudit()
 */
class AuditManager {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * @param array<string, string|int|null> $parameters named parameters in the order of their placeholders in $message
	 */
	public function log(Operation $operation, string $message, array $parameters): void {
		$this->eventDispatcher->dispatchTyped($operation->event($message, $parameters));
	}
}
