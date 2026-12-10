<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\AuditLog;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;

/**
 * Collects the audit events dispatched while a callback runs and asserts on them.
 */
trait RecordsAuditEvents {
	/**
	 * Runs the callback and returns the audit events dispatched meanwhile.
	 *
	 * @return list<CriticalActionPerformedEvent>
	 */
	private function recordAuditEvents(callable $callback): array {
		$events = [];
		$listener = static function (CriticalActionPerformedEvent $event) use (&$events): void {
			$events[] = $event;
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener(CriticalActionPerformedEvent::class, $listener);
		try {
			$callback();
		} finally {
			$dispatcher->removeListener(CriticalActionPerformedEvent::class, $listener);
		}
		return $events;
	}

	/**
	 * Asserts that exactly one recorded event carries the message, with the given parameters and operation.
	 *
	 * @param list<CriticalActionPerformedEvent> $events
	 * @param array<string, string|int> $parameters
	 */
	private function assertAuditEvent(array $events, string $operation, string $message, array $parameters): void {
		$matching = array_values(array_filter($events, static fn (CriticalActionPerformedEvent $event): bool => $event->getLogMessage() === $message));
		$this->assertCount(1, $matching);
		$this->assertSame($parameters, $matching[0]->getParameters());
		if (method_exists($matching[0], 'getOperation')) {
			$this->assertSame($operation, $matching[0]->getOperation());
		}
	}
}
