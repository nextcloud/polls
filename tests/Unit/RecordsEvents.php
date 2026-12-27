<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;

trait RecordsEvents {
	/**
	 * Runs the callback and returns the events of the given class dispatched meanwhile.
	 *
	 * @template T of Event
	 * @param class-string<T> $eventClass
	 * @return list<T>
	 */
	private function recordEvents(string $eventClass, callable $callback): array {
		$events = [];
		$listener = static function (Event $event) use (&$events): void {
			$events[] = $event;
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener($eventClass, $listener);
		try {
			$callback();
		} finally {
			$dispatcher->removeListener($eventClass, $listener);
		}
		return $events;
	}
}
