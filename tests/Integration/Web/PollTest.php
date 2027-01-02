<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Web;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class PollTest extends IntegrationTestCase {
	public function testCreateVoteAndDecide(): void {
		$poll = self::assertCreated($this->owner->web('POST', '/poll/add', ['type' => 'textPoll', 'title' => 'New poll']))['poll'];
		$this->deleteAfterTest($poll['id']);
		$option = self::assertCreated($this->owner->web('POST', "/poll/$poll[id]/option", ['option' => ['text' => 'Tea']]))['option'];
		self::assertCreated($this->owner->web('POST', "/poll/$poll[id]/share", ['type' => 'user', 'userId' => $this->participant->userId]));

		$result = self::assertOk($this->participant->web('PUT', '/vote', ['optionId' => $option['id'], 'setTo' => 'yes']));
		self::assertSame('yes', $result['vote']['answer']);

		self::assertOk($this->owner->web('PUT', "/poll/$poll[id]/close"));
		self::assertGreaterThan(0, self::assertOk($this->owner->web('PUT', "/option/$option[id]/confirm"))['option']['confirmed']);

		$content = self::assertOk($this->participant->web('GET', "/poll/$poll[id]"));
		self::assertTrue($content['poll']['status']['isExpired']);
		self::assertSame(1, $content['options'][0]['votes']['yes']);
	}

	public function testUpdate(): void {
		$pollId = $this->createPoll();

		self::assertOk($this->owner->web('PUT', "/poll/$pollId", ['poll' => ['title' => 'Changed']]));

		self::assertSame('Changed', self::assertOk($this->owner->web('GET', "/poll/$pollId/poll"))['poll']['configuration']['title']);
	}

	public function testAdminForbidsOpeningPollsToAllUsers(): void {
		$openId = $this->createPoll(configuration: ['access' => 'open']);
		$privateId = $this->createPoll();
		self::assertOk($this->admin->web('POST', '/settings/app', ['appSettings' => ['allowAllAccess' => false]]));

		try {
			self::assertRejected($this->owner->web('PUT', "/poll/$privateId", ['poll' => ['access' => 'open']]));
			self::assertSame('private', self::assertOk($this->owner->web('GET', "/poll/$privateId/poll"))['poll']['configuration']['access']);

			// Polls, which are already open, can still be edited
			self::assertOk($this->owner->web('PUT', "/poll/$openId", ['poll' => ['access' => 'open', 'title' => 'Changed']]));
		} finally {
			self::assertOk($this->admin->web('POST', '/settings/app', ['appSettings' => ['allowAllAccess' => true]]));
		}
	}

	/**
	 * @dataProvider foreignRequests
	 */
	public function testForeignPollsAreProtected(string $method, string $path, array $body = []): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		$before = self::assertOk($this->owner->web('GET', "/poll/$pollId"));

		$response = $this->stranger->web(
			$method,
			strtr($path, ['{pollId}' => $pollId, '{optionId}' => $optionId]),
			$body + ['optionId' => $optionId, 'pollId' => $pollId],
		);

		self::assertRejected($response);
		self::assertSame($before, self::assertOk($this->owner->web('GET', "/poll/$pollId")), 'The poll was changed by somebody without access');
	}

	public static function foreignRequests(): array {
		$requests = [
			['GET', '/poll/{pollId}'],
			['GET', '/poll/{pollId}/poll'],
			['PUT', '/poll/{pollId}', ['poll' => ['title' => 'Changed']]],
			['PUT', '/poll/{pollId}/lockAnonymous'],
			['POST', '/poll/{pollId}/confirmation'],
			['PUT', '/poll/{pollId}/toggleArchive'],
			['PUT', '/poll/{pollId}/close'],
			['PUT', '/poll/{pollId}/reopen'],
			['POST', '/poll/{pollId}/clone'],
			['PUT', '/poll/{pollId}/changeowner/polls-test-stranger'],
			['DELETE', '/poll/{pollId}'],
			['GET', '/poll/{pollId}/votes'],
			['PUT', '/vote', ['setTo' => 'yes']],
			['POST', '/poll/{pollId}/option', ['option' => ['text' => 'New']]],
			['POST', '/option/bulk', ['text' => 'New']],
			['POST', '/option/{optionId}/sequence', ['sequence' => ['unit' => ['id' => 'day', 'name' => 'Day'], 'stepWidth' => 1, 'repetitions' => 1]]],
			['POST', '/poll/{pollId}/options/reorder', ['options' => []]],
			['POST', '/poll/{pollId}/shift', ['step' => 1, 'unit' => 'day']],
			['POST', '/poll/{pollId}/publicshare'],
		];
		return array_combine(array_map(static fn (array $request): string => "$request[0] $request[1]", $requests), $requests);
	}

	public function testRecipientsOfStrictlyAnonymousPollsAreNotNamed(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		$this->invite($pollId, $this->participant);
		self::assertOk($this->participant->web('PUT', '/vote', ['optionId' => $optionId, 'setTo' => 'yes']));
		self::assertOk($this->owner->web('PUT', "/poll/$pollId", ['poll' => ['anonymous' => true]]));
		self::assertOk($this->owner->web('PUT', "/poll/$pollId/lockAnonymous"));

		$result = self::assertOk($this->owner->web('POST', "/poll/$pollId/confirmation"))['confirmations'];
		self::assertSame([[], []], [$result['sentMails'], $result['abortedMails']]);
		self::assertSame(1, $result['countSentMails'] + $result['countAbortedMails']);
	}

	public function testPollGroup(): void {
		$pollId = $this->createPoll();
		$group = self::assertOk($this->owner->web('POST', "/pollgroup/new/poll/$pollId", ['pollGroupName' => 'Group']))['pollGroup'];

		self::assertSame('Group', $group['name']);
		self::assertSame([$pollId], $group['pollIds']);

		// Groups without polls are removed
		self::assertOk($this->owner->web('DELETE', "/pollgroup/$group[id]/poll/$pollId"));
		self::assertNotContains($group['id'], array_column(self::assertOk($this->owner->web('GET', '/pollgroups'))['pollGroups'], 'id'));
	}
}
