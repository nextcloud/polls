<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class PollTest extends IntegrationTestCase {
	public function testCreate(): void {
		$poll = self::assertCreated($this->owner->ocs('POST', '/poll', ['type' => 'datePoll', 'title' => 'New poll']))['poll'];
		$this->deleteAfterTest($poll['id']);

		self::assertSame('datePoll', $poll['type']);
		self::assertSame('New poll', $poll['configuration']['title']);
		self::assertSame('private', $poll['configuration']['access']);
		self::assertSame($this->owner->userId, $poll['owner']['id']);
		self::assertSame('simple', $poll['votingVariant']);
		self::assertNotSame('simple', $poll['configuration']['timezoneName']);
		self::assertTrue($poll['currentUserStatus']['isOwner']);
		self::assertSame($poll['configuration'], self::assertOk($this->owner->ocs('GET', "/poll/$poll[id]"))['poll']['configuration']);
	}

	public function testInvalidPollsAreRejected(): void {
		self::assertRejected($this->owner->ocs('POST', '/poll', ['type' => 'textPoll', 'title' => '']), 400);
		self::assertRejected($this->owner->ocs('POST', '/poll', ['type' => 'unknown', 'title' => 'New poll']), 400);
	}

	public function testUnknownPollIsRejected(): void {
		self::assertRejected($this->owner->ocs('GET', '/poll/999999999'), 404);
	}

	public function testGetContainsTheWholePoll(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true]);
		$optionId = $this->createOption($pollId);
		$token = $this->invite($pollId, $this->participant);
		self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));
		$this->addComment($pollId, $this->participant);

		$content = self::assertOk($this->owner->ocs('GET', "/poll/$pollId"));

		self::assertSame($pollId, $content['poll']['id']);
		self::assertSame([$optionId], array_column($content['options'], 'id'));
		self::assertSame(['yes'], array_column($content['votes'], 'answer'));
		self::assertSame(['Hello'], array_column($content['comments'], 'comment'));
		self::assertSame([$token], array_column($content['shares'], 'token'));
		self::assertFalse($content['subscribed']);
	}

	public function testSharesAreOnlyVisibleForTheOwner(): void {
		$pollId = $this->createPoll();
		$this->invite($pollId, $this->participant);

		self::assertSame([], self::assertOk($this->participant->ocs('GET', "/poll/$pollId"))['shares']);
	}

	public function testUpdate(): void {
		$pollId = $this->createPoll();

		$result = self::assertOk($this->owner->ocs('PUT', "/poll/$pollId", ['pollConfiguration' => [
			'title' => 'Changed',
			'description' => 'Text',
			'allowMaybe' => true,
			'maxVotesPerUser' => 2,
		]]));

		$configuration = self::assertOk($this->owner->ocs('GET', "/poll/$pollId"))['poll']['configuration'];
		self::assertSame($configuration, $result['poll']['configuration']);
		self::assertSame('Changed', $configuration['title']);
		self::assertSame('Text', $configuration['description']);
		self::assertTrue($configuration['allowMaybe']);
		self::assertSame(2, $configuration['maxVotesPerUser']);
	}

	public function testListContainsAccessiblePollsOnly(): void {
		$privateId = $this->createPoll();
		$sharedId = $this->createPoll();
		$openId = $this->createPoll(configuration: ['access' => 'open']);
		$this->invite($sharedId, $this->participant);

		$list = fn ($client): array => array_values(array_intersect(
			[$privateId, $sharedId, $openId],
			array_column(self::assertOk($client->ocs('GET', '/polls'))['polls'], 'id'),
		));

		self::assertSame([$privateId, $sharedId, $openId], $list($this->owner));
		self::assertSame([$sharedId, $openId], $list($this->participant));
		self::assertSame([$openId], $list($this->stranger));
	}

	public function testCloseAndReopen(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);

		$poll = self::assertOk($this->owner->ocs('PUT', "/poll/$pollId/close"))['poll'];
		self::assertTrue($poll['status']['isExpired']);
		self::assertRejected($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));

		$poll = self::assertOk($this->owner->ocs('PUT', "/poll/$pollId/reopen"))['poll'];
		self::assertFalse($poll['status']['isExpired']);
		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));
	}

	public function testArchivedPollsAreHiddenFromParticipants(): void {
		$pollId = $this->createPoll();
		$this->invite($pollId, $this->participant);

		self::assertTrue(self::assertOk($this->owner->ocs('PUT', "/poll/$pollId/archive/toggle"))['poll']['status']['isArchived']);
		self::assertRejected($this->participant->ocs('GET', "/poll/$pollId"));

		self::assertFalse(self::assertOk($this->owner->ocs('PUT', "/poll/$pollId/archive/toggle"))['poll']['status']['isArchived']);
		self::assertOk($this->participant->ocs('GET', "/poll/$pollId"));
	}

	public function testClone(): void {
		$pollId = $this->createPoll(configuration: ['allowMaybe' => true]);
		$this->createOption($pollId, 'Tea');
		$this->invite($pollId, $this->participant);

		$clone = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/clone"))['poll'];
		$this->deleteAfterTest($clone['id']);

		self::assertNotSame($pollId, $clone['id']);
		self::assertTrue($clone['configuration']['allowMaybe']);
		$content = self::assertOk($this->owner->ocs('GET', "/poll/$clone[id]"));
		self::assertSame(['Tea'], array_column($content['options'], 'text'));
		self::assertSame([], $content['shares']);
	}

	public function testDelete(): void {
		$poll = self::assertCreated($this->owner->ocs('POST', '/poll', ['type' => 'textPoll', 'title' => 'Short life']))['poll'];

		self::assertOk($this->owner->ocs('DELETE', "/poll/$poll[id]"));

		self::assertRejected($this->owner->ocs('GET', "/poll/$poll[id]"), 404);
		self::assertRejected($this->owner->ocs('DELETE', "/poll/$poll[id]"), 404);
	}

	public function testGetAddresses(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));

		$addresses = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/addresses"))['addresses'];

		self::assertSame([$this->owner->userId], array_column($addresses, 'displayName'));
	}

	public function testTransferPollByAdmin(): void {
		$pollId = $this->createPoll();

		$poll = self::assertOk($this->admin->ocs('PUT', "/poll/$pollId/transfer/{$this->participant->userId}"))['transferred'];

		self::assertSame($this->participant->userId, $poll['owner']['id']);
		self::assertRejected($this->owner->ocs('GET', "/poll/$pollId"));
	}

	public function testTransferAllPollsByAdmin(): void {
		$pollIds = [$this->createPoll(), $this->createPoll()];

		$path = "/poll/transfer/{$this->owner->userId}/{$this->participant->userId}";
		$transferred = self::assertOk($this->admin->ocs('PUT', $path))['transferred'];

		self::assertEqualsCanonicalizing($pollIds, array_column($transferred, 'id'));
		self::assertRejected($this->owner->ocs('GET', "/poll/$pollIds[0]"));
	}
}
