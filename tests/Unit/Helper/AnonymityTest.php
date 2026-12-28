<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Helper;

use OCA\Polls\Event\CommentEvent;
use OCA\Polls\Event\OptionEvent;
use OCA\Polls\Event\PollEvent;
use OCA\Polls\Event\ShareEvent;
use OCA\Polls\Event\VoteEvent;
use OCA\Polls\Helper\Anonymity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AnonymityTest extends TestCase {
	/**
	 * Event, actor and who may be informed in open, anonymous and locked anonymous polls
	 */
	public static function eventProvider(): array {
		return [
			'vote' => [VoteEvent::SET, 'bob', 'all', 'owner', 'nobody'],
			'vote of owner' => [VoteEvent::SET, 'owner', 'all', 'owner', 'nobody'],
			'comment' => [CommentEvent::ADD, 'bob', 'all', 'owner', 'nobody'],
			'proposed option' => [OptionEvent::ADD, 'bob', 'all', 'owner', 'nobody'],
			'registration' => [ShareEvent::REGISTRATION, 'bob', 'all', 'owner', 'nobody'],
			'option of owner' => [OptionEvent::ADD, 'owner', 'all', 'all', 'all'],
			'confirmed option' => [OptionEvent::CONFIRM, 'bob', 'all', 'all', 'all'],
			'closed poll' => [PollEvent::CLOSE, 'owner', 'all', 'all', 'all'],
		];
	}

	#[DataProvider('eventProvider')]
	public function testWhoMayBeInformed(string $eventId, string $actor, string ...$expected): void {
		foreach ([0, 1, -1] as $key => $anonymous) {
			$informed = array_filter(['owner', 'carol'], fn (string $userId) => Anonymity::mayBeInformed($userId, $eventId, $actor, 'owner', $anonymous));
			$this->assertSame(match ($expected[$key]) {
				'all' => ['owner', 'carol'],
				'owner' => ['owner'],
				'nobody' => [],
			}, $informed, "anonymous: $anonymous");
		}
	}
}
