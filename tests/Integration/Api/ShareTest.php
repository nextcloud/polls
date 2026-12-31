<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\Http\ApiResponse;
use OCA\Polls\Tests\Integration\IntegrationTestCase;

class ShareTest extends IntegrationTestCase {
	public function testInvitedPersonGetsAccess(): void {
		$pollId = $this->createPoll();
		self::assertRejected($this->participant->ocs('GET', "/poll/$pollId"));

		$token = $this->invite($pollId, $this->participant);
		self::assertOk($this->participant->ocs('GET', "/poll/$pollId"));

		self::assertOk($this->owner->ocs('DELETE', "/share/$token"));
		self::assertRejected($this->participant->ocs('GET', "/poll/$pollId"));

		self::assertOk($this->owner->ocs('PUT', "/share/$token/restore"));
		self::assertOk($this->participant->ocs('GET', "/poll/$pollId"));
	}

	public function testList(): void {
		$pollId = $this->createPoll();
		$tokens = [$this->invite($pollId, $this->participant), $this->createPublicShare($pollId)];

		$shares = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/shares"))['shares'];

		self::assertEqualsCanonicalizing($tokens, array_column($shares, 'token'));
		self::assertEqualsCanonicalizing(['user', 'public'], array_column($shares, 'type'));
	}

	public function testLockedParticipantsCannotVote(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		$token = $this->invite($pollId, $this->participant);

		self::assertTrue(self::assertOk($this->owner->ocs('PUT', "/share/$token/lock"))['share']['locked']);
		self::assertRejected($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));

		self::assertFalse(self::assertOk($this->owner->ocs('PUT', "/share/$token/unlock"))['share']['locked']);
		self::assertOk($this->participant->ocs('PUT', "/option/$optionId/vote/yes"));
	}

	public function testSendInvitation(): void {
		$pollId = $this->createPoll();
		$token = $this->invite($pollId, $this->participant);

		$result = self::assertOk($this->owner->ocs('PUT', "/share/$token/invite"));

		// The participant has no email address, but gets a notification
		self::assertSame([], $result['sentResult']['sentMails']);
	}

	public function testRegisterExternalParticipant(): void {
		$token = $this->createPublicShare($pollId = $this->createPoll());
		self::assertSame('public', self::assertOk($this->anonymous->ocs('GET', "/share/$token"))['share']['type']);

		$share = self::assertCreated($this->anonymous->ocs('POST', "/s/$token/register", ['displayName' => 'Jane Doe']))['share'];

		self::assertSame('external', $share['type']);
		self::assertSame($pollId, $share['pollId']);
		self::assertSame('Jane Doe', $share['user']['displayName']);
		self::assertNotSame($token, $share['token']);
	}

	public function testRegistrationNeedsAName(): void {
		$token = $this->createPublicShare($this->createPoll());

		self::assertRejected($this->anonymous->ocs('POST', "/s/$token/register", ['displayName' => '']), 400);
	}

	public function testExternalParticipantChangesEmailAddress(): void {
		$publicToken = $this->createPublicShare($this->createPoll());
		$token = self::assertCreated($this->anonymous->ocs('POST', "/s/$publicToken/register", ['displayName' => 'Jane Doe']))['share']['token'];

		$share = self::assertOk($this->setEmailAddress($token, 'jane@example.com'))['share'];
		self::assertSame('jane@example.com', $share['user']['emailAddress']);
		self::assertRejected($this->setEmailAddress($token, 'invalid'), 400);

		$share = self::assertOk($this->anonymous->ocs('DELETE', "/s/$token/email"))['share'];
		self::assertSame('', $share['user']['emailAddress']);
	}

	public function testUnknownShare(): void {
		self::assertRejected($this->anonymous->ocs('GET', '/share/unknown'), 404);
	}

	public function testUnknownShareCannotBeInvited(): void {
		self::assertRejected($this->owner->ocs('PUT', '/share/unknown/invite'), 404);
	}

	protected function setEmailAddress(string $token, string $emailAddress): ApiResponse {
		return $this->anonymous->ocs('PUT', "/s/$token/email", ['emailAddress' => $emailAddress]);
	}
}
