<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Api;

use OCA\Polls\Tests\Integration\IntegrationTestCase;
use OCA\Polls\Tests\Integration\Http\OpenApiSpecification;

class AccessTest extends IntegrationTestCase {
	private const PREFIX = '/ocs/v2.php/apps/polls/api/v1.0';

	/**
	 * @dataProvider protectedEndpoints
	 */
	public function testLoginIsRequired(string $method, string $path): void {
		$response = $this->anonymous->ocs($method, preg_replace('/{\w+}/', '1', $path));

		self::assertSame(401, $response->status, (string)$response);
	}

	/**
	 * @dataProvider adminEndpoints
	 */
	public function testAdminIsRequired(string $method, string $path): void {
		$response = $this->stranger->ocs($method, preg_replace('/{\w+}/', '1', $path));

		self::assertSame(403, $response->status, (string)$response);
	}

	/**
	 * @dataProvider foreignRequests
	 */
	public function testForeignPollsAreProtected(string $method, string $path, array $body = []): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true]);
		$optionId = $this->createOption($pollId);
		$token = $this->invite($pollId, $this->participant);
		$commentId = self::assertOk($this->owner->ocs('POST', "/poll/$pollId/comment", ['comment' => 'Hello']))['comment']['id'];
		$before = $this->getContent($pollId);

		$response = $this->stranger->ocs($method, strtr($path, [
			'{pollId}' => $pollId,
			'{optionId}' => $optionId,
			'{commentId}' => $commentId,
			'{token}' => $token,
		]), $body);

		self::assertRejected($response);
		self::assertSame($before, $this->getContent($pollId), 'The poll was changed by somebody without access');
	}

	/**
	 * These endpoints answer without an error, but must not reveal anything
	 */
	public function testForeignListsAreEmpty(): void {
		$pollId = $this->createPoll(configuration: ['allowComment' => true]);
		$this->invite($pollId, $this->participant);
		self::assertOk($this->owner->ocs('POST', "/poll/$pollId/comment", ['comment' => 'Hello']));

		self::assertSame([], self::assertOk($this->stranger->ocs('GET', "/poll/$pollId/comments"))['comments']);
		self::assertSame([], self::assertOk($this->stranger->ocs('GET', "/poll/$pollId/shares"))['shares']);
		self::assertFalse(self::assertOk($this->stranger->ocs('PUT', "/poll/$pollId/subscription"))['subscribed']);
	}

	public static function protectedEndpoints(): array {
		return self::getEndpoints(static fn (array $endpoint): bool => !$endpoint['isPublic']);
	}

	public static function adminEndpoints(): array {
		return self::getEndpoints(static fn (array $endpoint): bool => $endpoint['isAdmin']);
	}

	public static function foreignRequests(): array {
		$requests = [
			['GET', '/poll/{pollId}'],
			['PUT', '/poll/{pollId}', ['pollConfiguration' => ['title' => 'Changed']]],
			['DELETE', '/poll/{pollId}'],
			['PUT', '/poll/{pollId}/archive/toggle'],
			['PUT', '/poll/{pollId}/close'],
			['PUT', '/poll/{pollId}/reopen'],
			['POST', '/poll/{pollId}/clone'],
			['GET', '/poll/{pollId}/addresses'],
			['GET', '/poll/{pollId}/subscription'],
			['GET', '/poll/{pollId}/watch', ['mode' => 'noPolling', 'offset' => 0]],
			['GET', '/poll/{pollId}/options'],
			['POST', '/poll/{pollId}/option', ['option' => ['text' => 'New']]],
			['POST', '/poll/{pollId}/options', ['text' => "New 1\nNew 2"]],
			['PUT', '/option/{optionId}', ['text' => 'Changed']],
			['DELETE', '/option/{optionId}'],
			['PUT', '/option/{optionId}/restore'],
			['PUT', '/option/{optionId}/confirm'],
			['PUT', '/option/{optionId}/order/2'],
			['GET', '/poll/{pollId}/votes'],
			['PUT', '/option/{optionId}/vote/yes'],
			['DELETE', '/poll/{pollId}/user/polls-test-participant'],
			['DELETE', '/poll/{pollId}/votes/orphaned'],
			['POST', '/poll/{pollId}/comment', ['comment' => 'New']],
			['DELETE', '/comment/{commentId}'],
			['POST', '/comment/{commentId}/restore'],
			['POST', '/poll/{pollId}/share/public'],
			['POST', '/poll/{pollId}/share/user', ['userId' => 'polls-test-stranger']],
			['DELETE', '/share/{token}'],
			['PUT', '/share/{token}/restore'],
			['PUT', '/share/{token}/lock'],
			['PUT', '/share/{token}/unlock'],
		];
		return array_combine(array_map(static fn (array $request): string => "$request[0] $request[1]", $requests), $requests);
	}

	private static function getEndpoints(callable $filter): array {
		return array_map(
			static fn (array $endpoint): array => [$endpoint['method'], substr($endpoint['path'], strlen(self::PREFIX))],
			array_filter(OpenApiSpecification::getInstance()->getEndpoints(), $filter),
		);
	}

	/**
	 * Everything of the poll, which is visible for the owner
	 */
	private function getContent(int $pollId): array {
		return self::assertOk($this->owner->ocs('GET', "/poll/$pollId"));
	}
}
