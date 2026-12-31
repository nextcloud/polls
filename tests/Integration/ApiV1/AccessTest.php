<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\ApiV1;

use OCA\Polls\Tests\Integration\Api\AccessTest as AccessV2Test;

/**
 * Version 1.0 is deprecated, remove the folder together with it
 */
class AccessTest extends AccessV2Test {
	protected const API_VERSION = 'v1.0';

	/**
	 * These endpoints answer without an error, but must not reveal anything
	 */
	public function testForeignListsAreEmpty(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true]);
		$this->invite($pollId, $this->participant);
		$this->addComment($pollId, $this->owner);

		self::assertSame([], self::assertOk($this->stranger->ocs('GET', "/poll/$pollId/comments"))['comments']);
		self::assertSame([], self::assertOk($this->stranger->ocs('GET', "/poll/$pollId/shares"))['shares']);
		self::assertFalse(self::assertOk($this->stranger->ocs('PUT', "/poll/$pollId/subscription"))['subscribed']);
	}

	public static function foreignRequests(): array {
		$requests = parent::foreignRequests();
		unset(
			$requests['GET /poll/{pollId}/comments'],
			$requests['GET /poll/{pollId}/shares'],
			$requests['PUT /poll/{pollId}/subscription'],
			$requests['PUT /comment/{commentId}/restore'],
		);
		return [...$requests, 'POST /comment/{commentId}/restore' => ['POST', '/comment/{commentId}/restore']];
	}
}
