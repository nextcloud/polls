<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;
use OCA\Polls\Tests\Integration\Http\ApiClient;

class CommentTest extends IntegrationTestCase {
	protected const RESTORE_METHOD = 'PUT';

	public function testCommentsHaveToBeAllowed(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => false]);
		$this->invite($pollId, $this->participant);

		self::assertRejected($this->participant->ocs('POST', "/poll/$pollId/comment", ['comment' => 'Hello']));
	}

	public function testAddDeleteAndRestore(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true]);
		$this->invite($pollId, $this->participant);

		$comment = $this->addComment($pollId, $this->participant);
		self::assertSame($this->participant->userId, $comment['user']['id']);

		self::assertOk($this->participant->ocs('DELETE', "/comment/$comment[id]"));
		self::assertNotSame([0], array_column($this->getComments($this->owner, $pollId), 'deleted'));

		self::assertOk($this->participant->ocs(static::RESTORE_METHOD, "/comment/$comment[id]/restore"));
		self::assertSame([0], array_column($this->getComments($this->owner, $pollId), 'deleted'));
	}

	public function testConfidentialCommentsAreHiddenFromOthers(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true, 'access' => 'open']);
		$this->addComment($pollId, $this->participant, 'Secret', true);

		self::assertSame(['Secret'], array_column($this->getComments($this->participant, $pollId), 'comment'));
		self::assertSame(['Secret'], array_column($this->getComments($this->owner, $pollId), 'comment'));
		self::assertSame([], $this->getComments($this->stranger, $pollId));
	}

	public function testListIsEmptyIfCommentsAreNotAllowed(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => false]);
		$this->invite($pollId, $this->participant);

		self::assertSame([], $this->getComments($this->participant, $pollId));
	}

	public function testUnknownCommentDoesNotRevealTheQuery(): void {
		$response = $this->owner->ocs('DELETE', '/comment/999999999');

		self::assertSame(404, $response->status);
		self::assertStringNotContainsString('SELECT', $response->body);
	}

	private function getComments(ApiClient $client, int $pollId): array {
		return self::assertOk($client->ocs('GET', "/poll/$pollId/comments"))['comments'];
	}
}
