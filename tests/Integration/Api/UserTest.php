<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;
use OCP\IUserManager;
use OCP\Server;

class UserTest extends IntegrationTestCase {
	public function testSession(): void {
		$session = self::assertOk($this->owner->ocs('GET', '/session'));

		self::assertSame($this->owner->userId, $session['currentUser']['id']);
		self::assertFalse($session['currentUser']['isAdmin']);
		self::assertTrue($session['appPermissions']['pollCreation']);
	}

	public function testWritePreferences(): void {
		foreach ([10, 20] as $offset) {
			$preferences = self::assertOk($this->owner->ocs('POST', '/preferences', ['preferences' => ['relevantOffset' => $offset]]))['preferences'];
			self::assertSame($offset, $preferences['relevantOffset']);
		}
	}

	public function testNewAccountWritesPreferences(): void {
		$client = self::createUser('polls-test-' . uniqid());
		try {
			self::assertOk($client->ocs('POST', '/preferences', ['preferences' => ['relevantOffset' => 10]]));
		} finally {
			Server::get(IUserManager::class)->get($client->userId)?->delete();
		}
	}

	public function testSubscription(): void {
		Server::get(IUserManager::class)->get($this->owner->userId)->setSystemEMailAddress('owner@example.com');
		$pollId = $this->createPoll();

		foreach (['PUT' => true, 'DELETE' => false] as $method => $isSubscribed) {
			self::assertSame($isSubscribed, self::assertOk($this->owner->ocs($method, "/poll/$pollId/subscription"))['subscribed']);
			self::assertSame($isSubscribed, self::assertOk($this->owner->ocs('GET', "/poll/$pollId/subscription"))['subscribed']);
		}
	}
}
