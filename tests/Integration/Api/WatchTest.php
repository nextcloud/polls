<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class WatchTest extends IntegrationTestCase {
	public function testWatchReportsChanges(): void {
		$start = time() - 1;
		$pollId = $this->createPoll();
		$this->invite($pollId, $this->participant);
		$this->createOption($pollId);
		$mode = self::assertOk($this->owner->ocs('GET', '/session'))['appSettings']['updateType'];

		// Changes are not reported to the client, which caused them
		$response = $this->participant->ocs('GET', "/poll/$pollId/watch", ['mode' => $mode, 'offset' => $start]);

		$updates = self::assertOk($response)['updates'];
		self::assertContains('options', array_column($updates, 'table'));
		self::assertSame([$pollId], array_values(array_unique(array_column($updates, 'pollId'))));
	}

	public function testUnexpectedModeIsRejected(): void {
		$pollId = $this->createPoll();

		self::assertRejected($this->owner->ocs('GET', "/poll/$pollId/watch", ['mode' => 'unknown', 'offset' => 0]), 409);
	}
}
