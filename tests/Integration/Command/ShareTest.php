<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Command;

use OCA\Polls\Tests\Integration\IntegrationTestCase;

class ShareTest extends IntegrationTestCase {
	public function testAddAndRemove(): void {
		$pollId = $this->createPoll();
		$options = ["--user={$this->participant->userId}", '--email=jane@example.com'];

		self::assertSame([0, 'Users successfully invited to poll.'], $this->occ('polls:share:add', (string)$pollId, ...$options));
		self::assertEqualsCanonicalizing(['user', 'external'], $this->getShareTypes($pollId));
		self::assertOk($this->participant->ocs('GET', "/poll/$pollId"));

		self::assertSame([0, 'Poll invitations successfully revoked.'], $this->occ('polls:share:remove', (string)$pollId, ...$options));
		self::assertSame([], $this->getShareTypes($pollId));
		self::assertRejected($this->participant->ocs('GET', "/poll/$pollId"));
	}

	public function testExistingSharesAreKept(): void {
		$pollId = $this->createPoll();
		$token = $this->invite($pollId, $this->participant);

		$this->occ('polls:share:add', (string)$pollId, "--user={$this->participant->userId}");

		self::assertSame([$token], array_column(self::assertOk($this->owner->ocs('GET', "/poll/$pollId/shares"))['shares'], 'token'));
	}

	public function testUnknownPoll(): void {
		self::assertSame([1, 'Poll not found.'], $this->occ('polls:share:add', '999999999'));
		self::assertSame([1, 'Poll not found.'], $this->occ('polls:share:remove', '999999999'));
	}

	/**
	 * Run occ in its own process, because it has other permissions than a web request
	 *
	 * @return array{int, string} Exit code and output
	 */
	private function occ(string ...$arguments): array {
		$command = [PHP_BINARY, \OC::$SERVERROOT . '/occ', '--no-ansi', ...$arguments];
		exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);
		return [$exitCode, trim(implode("\n", $output))];
	}

	/**
	 * @return string[]
	 */
	private function getShareTypes(int $pollId): array {
		$shares = self::assertOk($this->owner->ocs('GET', "/poll/$pollId/shares"))['shares'];
		return array_column(array_filter($shares, static fn (array $share): bool => !$share['deleted']), 'type');
	}
}
