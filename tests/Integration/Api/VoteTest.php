<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class VoteTest extends IntegrationTestCase {
	public function testVote(): void {
		$pollId = $this->createPoll(configuration: ['allowMaybe' => true]);
		$optionId = $this->createOption($pollId, 'Tea');
		$this->invite($pollId, $this->participant);

		foreach (['yes', 'maybe', 'no'] as $answer) {
			$vote = self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/$answer"))['vote'];
			self::assertSame($answer, $vote['answer'] ?? 'no');
		}

		self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));
		$votes = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/votes"))['votes'];
		self::assertSame([['Tea', 'yes', $this->participant->userId]], array_map(
			static fn (array $vote): array => [$vote['optionText'], $vote['answer'], $vote['user']['id']],
			$votes,
		));
	}

	public function testVoteLimitPerParticipant(): void {
		$pollId = $this->createPoll(configuration: ['maxVotesPerUser' => 1]);
		$first = $this->createOption($pollId, 'Tea');
		$second = $this->createOption($pollId, 'Coffee');

		self::assertOk($this->owner->ocs('PUT', "/option/$first/vote/yes"));
		self::assertRejected($this->owner->ocs('PUT', "/option/$second/vote/yes"));
	}

	public function testVoteLimitPerOption(): void {
		$pollId = $this->createPoll(configuration: ['maxVotesPerOption' => 1]);
		$optionId = $this->createOption($pollId);
		$this->invite($pollId, $this->participant);

		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));
		self::assertRejected($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));
	}

	public function testHiddenResultsContainOwnVotesOnly(): void {
		$pollId = $this->createPoll(configuration: ['showResults' => 'never']);
		$optionId = $this->createOption($pollId);
		$this->invite($pollId, $this->participant);
		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));
		self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));

		$votes = self::assertOk($this->participant->ocs('GET', "/poll/$pollId/votes"))['votes'];

		self::assertSame([$this->participant->userId], array_column(array_column($votes, 'user'), 'id'));
	}

	public function testAnonymousVotesDoNotRevealNames(): void {
		$pollId = $this->createPoll(configuration: ['anonymous' => true]);
		$optionId = $this->createOption($pollId);
		$this->invite($pollId, $this->participant);
		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));

		$response = $this->participant->ocs('GET', "/poll/$pollId/votes");

		self::assertCount(1, self::assertOk($response)['votes']);
		self::assertStringNotContainsString($this->owner->userId, $response->body);
	}

	public function testDeleteVotesOfParticipant(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		$this->invite($pollId, $this->participant);
		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/vote/yes"));
		self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));

		self::assertRejected($this->participant->ocs('DELETE', "/poll/$pollId/user/{$this->owner->userId}"));
		self::assertOk($this->owner->ocs('DELETE', "/poll/$pollId/user/{$this->participant->userId}"));

		$votes = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/votes"))['votes'];
		self::assertSame([$this->owner->userId], array_column(array_column($votes, 'user'), 'id'));
	}

	/**
	 * Votes are kept, when an option is deleted
	 */
	public function testDeleteOrphanedVotes(): void {
		$pollId = $this->createPoll();
		$deleted = $this->createOption($pollId, 'Tea');
		$kept = $this->createOption($pollId, 'Coffee');
		self::assertOk($this->owner->ocs('PUT', "/option/$deleted/vote/yes"));
		self::assertOk($this->owner->ocs('PUT', "/option/$kept/vote/yes"));
		self::assertOk($this->owner->ocs('DELETE', "/option/$deleted"));

		self::assertOk($this->owner->ocs('DELETE', "/poll/$pollId/votes/orphaned"));
		self::assertOk($this->owner->ocs('PUT', "/option/$deleted/restore"));

		$votes = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/votes"))['votes'];
		self::assertSame(['Coffee'], array_column($votes, 'optionText'));
	}
}
