<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Web;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class UserTest extends IntegrationTestCase {
	public function testWritePreferences(): void {
		self::assertOk($this->owner->web('POST', '/preferences', ['preferences' => ['relevantOffset' => 10]]));

		self::assertSame(10, self::assertOk($this->owner->web('GET', '/preferences'))['preferences']['relevantOffset']);
	}

	public function testSearchUsers(): void {
		$result = self::assertOk($this->owner->web('GET', '/search/users/' . $this->participant->userId, ['types' => '0']));

		self::assertContains($this->participant->userId, array_column($result['siteusers'], 'id'));
	}

	public function testAdminReadsSettingsAndPolls(): void {
		$pollId = $this->createPoll();

		self::assertArrayHasKey('appSettings', self::assertOk($this->admin->web('GET', '/settings/app')));
		self::assertContains($pollId, array_column(self::assertOk($this->admin->web('GET', '/administration/polls')), 'id'));
	}
}
