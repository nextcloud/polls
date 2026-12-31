<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Web;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class PublicPollTest extends IntegrationTestCase {
	private int $pollId;
	private int $optionId;
	/** Token of the external participant */
	private string $token;

	protected function setUp(): void {
		parent::setUp();
		$this->pollId = $this->createPoll(configuration: ['allowComment' => true, 'allowProposals' => 'allow']);
		$this->optionId = $this->createOption($this->pollId, 'Tea');
		$publicToken = $this->createPublicShare($this->pollId);
		$this->token = self::assertCreated($this->anonymous->web('POST', "/s/$publicToken/register", ['displayName' => 'Jane Doe']))['share']['token'];
	}

	public function testVote(): void {
		$vote = ['optionId' => $this->optionId, 'setTo' => 'yes'];
		self::assertOk($this->anonymous->web('PUT', "/s/$this->token/vote", $vote));

		$result = self::assertOk($this->owner->web('GET', "/poll/$this->pollId/votes"));
		self::assertSame(['yes'], array_column($result['votes'], 'answer'));
		self::assertSame(['Jane Doe'], array_column($result['voters'], 'displayName'));
	}

	public function testDeleteOwnVotes(): void {
		self::assertOk($this->anonymous->web('PUT', "/s/$this->token/vote", ['optionId' => $this->optionId, 'setTo' => 'yes']));

		self::assertOk($this->anonymous->web('DELETE', "/s/$this->token/user"));

		self::assertSame([], self::assertOk($this->anonymous->web('GET', "/s/$this->token/votes"))['votes']);
	}

	public function testReadPoll(): void {
		self::assertSame($this->pollId, self::assertOk($this->anonymous->web('GET', "/s/$this->token/poll"))['poll']['id']);
		self::assertSame(['Tea'], array_column(self::assertOk($this->anonymous->web('GET', "/s/$this->token/options"))['options'], 'text'));
		self::assertSame('Jane Doe', self::assertOk($this->anonymous->web('GET', "/s/$this->token/session"))['currentUser']['displayName']);
	}

	public function testPropose(): void {
		$option = self::assertCreated($this->anonymous->web('POST', "/s/$this->token/option", ['option' => ['text' => 'Coffee']]))['option'];
		self::assertSame('Jane Doe', $option['owner']['displayName']);

		self::assertOk($this->anonymous->web('DELETE', "/s/$this->token/option/$option[id]"));
	}

	public function testComment(): void {
		self::assertOk($this->anonymous->web('POST', "/s/$this->token/comment", ['message' => 'Hello']));

		self::assertSame(['Hello'], array_column(self::assertOk($this->anonymous->web('GET', "/s/$this->token/comments"))['comments'], 'comment'));
	}

	public function testChangeName(): void {
		$share = self::assertOk($this->anonymous->web('PUT', "/s/$this->token/name/" . rawurlencode('Jane Roe')))['share'];

		self::assertSame('Jane Roe', $share['user']['displayName']);
	}

	public function testUnknownTokenIsNotFound(): void {
		self::assertSame(404, $this->anonymous->web('GET', '/s/unknown/poll')->status);
	}

	public function testDeletedShareIsNotFound(): void {
		self::assertOk($this->owner->web('DELETE', "/share/$this->token"));

		self::assertSame(404, $this->anonymous->web('GET', "/s/$this->token/poll")->status);
	}
}
