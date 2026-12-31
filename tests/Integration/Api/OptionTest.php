<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class OptionTest extends IntegrationTestCase {
	private const DAY = 86400;
	protected const ISO_TIMESTAMP = 'isoTimestamp';

	public function testAddTextOption(): void {
		$pollId = $this->createPoll();

		$result = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", ['option' => ['text' => 'Tea']]));

		self::assertSame('Tea', $result['option']['text']);
		self::assertSame(['Tea'], $this->getTexts($pollId));
	}

	public function testAddDateOption(): void {
		$pollId = $this->createPoll('datePoll');

		$option = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", ['option' => [
			'isoTimestamp' => '2035-05-01T10:00:00+00:00',
			'isoDuration' => 'PT1H',
		]]))['option'];

		self::assertSame(strtotime('2035-05-01T10:00:00+00:00'), $option['timestamp']);
		self::assertSame(3600, $option['duration']);
	}

	public function testAddSequence(): void {
		$pollId = $this->createPoll('datePoll');

		$result = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", [
			'option' => ['isoTimestamp' => '2035-05-01T10:00:00+00:00', 'isoDuration' => 'PT1H'],
			'sequence' => ['unit' => ['id' => 'day', 'name' => 'Day'], 'stepWidth' => 1, 'repetitions' => 2],
		]));

		$timestamps = array_column($result['options'], 'timestamp');
		self::assertSame([self::DAY, self::DAY], [$timestamps[1] - $timestamps[0], $timestamps[2] - $timestamps[1]]);
	}

	public function testAddWithOwnVote(): void {
		$pollId = $this->createPoll();

		$result = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", ['option' => ['text' => 'Tea'], 'voteYes' => true]));

		self::assertSame(['yes'], array_column($result['votes'], 'answer'));
	}

	public function testDuplicateReturnsTheExistingOption(): void {
		$pollId = $this->createPoll();

		self::assertSame($this->createOption($pollId, 'Tea'), $this->createOption($pollId, 'Tea'));
		self::assertSame(['Tea'], $this->getTexts($pollId));
	}

	public function testAddBulk(): void {
		$pollId = $this->createPoll();

		$options = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/options", ['text' => "Tea\nCoffee"]))['options'];

		self::assertSame(['Tea', 'Coffee'], array_column($options, 'text'));
	}

	public function testUpdate(): void {
		$optionId = $this->createOption($pollId = $this->createPoll(), 'Tea');

		self::assertOk($this->owner->ocs('PUT', "/option/$optionId", ['text' => 'Coffee']));

		self::assertSame(['Coffee'], $this->getTexts($pollId));
	}

	public function testUpdateDate(): void {
		$pollId = $this->createPoll('datePoll');
		$option = ['isoTimestamp' => '2035-05-01T10:00:00+00:00', 'isoDuration' => 'PT1H'];
		$optionId = self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", ['option' => $option]))['option']['id'];

		$option = self::assertOk($this->owner->ocs('PUT', "/option/$optionId", [
			static::ISO_TIMESTAMP => '2035-05-02T10:00:00+00:00',
			'isoDuration' => 'PT2H',
		]))['option'];

		self::assertSame(strtotime('2035-05-02T10:00:00+00:00'), $option['timestamp']);
		self::assertSame(7200, $option['duration']);
	}

	public function testTextIsRequired(): void {
		$optionId = $this->createOption($this->createPoll());

		self::assertRejected($this->owner->ocs('PUT', "/option/$optionId", ['text' => '']), 400);
	}

	public function testDeleteAndRestore(): void {
		$optionId = $this->createOption($pollId = $this->createPoll());

		self::assertGreaterThan(0, self::assertOk($this->owner->ocs('DELETE', "/option/$optionId"))['option']['deleted']);
		self::assertRejected($this->owner->ocs('PUT', "/option/$optionId/vote/yes"), 404);

		self::assertSame(0, self::assertOk($this->owner->ocs('PUT', "/option/$optionId/restore"))['option']['deleted']);
		self::assertCount(1, $this->getTexts($pollId));
	}

	public function testConfirmIsToggled(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId);
		self::assertOk($this->owner->ocs('PUT', "/poll/$pollId/close"));

		self::assertGreaterThan(0, self::assertOk($this->owner->ocs('PUT', "/option/$optionId/confirm"))['option']['confirmed']);
		self::assertSame(0, self::assertOk($this->owner->ocs('PUT', "/option/$optionId/confirm"))['option']['confirmed']);
	}

	public function testSetOrder(): void {
		$pollId = $this->createPoll();
		$optionId = $this->createOption($pollId, 'Tea');
		$this->createOption($pollId, 'Coffee');
		$this->createOption($pollId, 'Water');

		self::assertOk($this->owner->ocs('PUT', "/option/$optionId/order/3"));

		self::assertSame(['Coffee', 'Water', 'Tea'], $this->getTexts($pollId));
	}

	public function testProposalsHaveToBeAllowed(): void {
		$pollId = $this->createPoll();
		$this->invite($pollId, $this->participant);
		$proposal = ['option' => ['text' => 'Proposal']];

		self::assertRejected($this->participant->ocs('POST', "/poll/$pollId/option", $proposal));

		self::assertOk($this->owner->ocs('PUT', "/poll/$pollId", ['pollConfiguration' => ['allowProposals' => 'allow']]));
		$option = self::assertCreated($this->participant->ocs('POST', "/poll/$pollId/option", $proposal))['option'];
		self::assertSame($this->participant->userId, $option['owner']['id']);
	}

	/**
	 * @return string[]
	 */
	private function getTexts(int $pollId): array {
		return array_column(self::assertOk($this->owner->ocs('GET', "/poll/$pollId/options"))['options'], 'text');
	}
}
