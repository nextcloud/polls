<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\AppInfo;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Listeners are only called for the exact class of an event, never for its parent classes.
 * So every event has to be registered explicitly in Application::register().
 */
class EventRegistrationTest extends TestCase {
	public function testEveryEventHasAListener(): void {
		$dispatcher = Server::get(IEventDispatcher::class);
		$missing = [];

		foreach (glob(__DIR__ . '/../../../lib/Event/*.php') as $file) {
			$class = 'OCA\\Polls\\Event\\' . basename($file, '.php');
			if (!(new \ReflectionClass($class))->isAbstract() && !$dispatcher->hasListeners($class)) {
				$missing[] = $class;
			}
		}

		$this->assertSame([], $missing);
	}
}
