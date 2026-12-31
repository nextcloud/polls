<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration;

use GuzzleHttp\Exception\ConnectException;
use OCA\Polls\Tests\Integration\Http\ApiClient;
use OCA\Polls\Tests\Integration\Http\ApiResponse;
use OCP\IUserManager;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests, which send requests to a running server
 *
 * The test process only creates the accounts, everything else has to be done by requests.
 */
abstract class IntegrationTestCase extends TestCase {
	/** Version of the public API, which is used by the tests */
	protected const API_VERSION = 'v2';

	/** @var array<string, ApiClient> */
	private static array $clients = [];

	/** Creates the polls */
	protected ApiClient $owner;
	/** Has to be invited by the test */
	protected ApiClient $participant;
	/** Has nothing to do with the polls and must not be invited */
	protected ApiClient $stranger;
	/** Set POLLS_TEST_ADMIN and POLLS_TEST_ADMIN_PASSWORD, if the account of the server is not admin/admin */
	protected ApiClient $admin;
	/** Not logged in */
	protected ApiClient $anonymous;

	/** @var int[] */
	private array $pollIds = [];

	/**
	 * The accounts are used by all tests, because creating them takes a while
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		// Requests with unknown tokens are slowed down and finally blocked, if the tests are repeated
		foreach (['127.0.0.1', '::1'] as $ipAddress) {
			Server::get(IThrottler::class)->resetDelayForIP($ipAddress);
		}
		if (self::$clients) {
			return;
		}
		foreach (['owner', 'participant', 'stranger'] as $name) {
			self::$clients[$name] = self::createUser("polls-test-$name");
		}
		self::$clients['admin'] = new ApiClient(getenv('POLLS_TEST_ADMIN') ?: 'admin', getenv('POLLS_TEST_ADMIN_PASSWORD') ?: 'admin');

		register_shutdown_function(static function (): void {
			foreach (['owner', 'participant', 'stranger'] as $name) {
				Server::get(IUserManager::class)->get("polls-test-$name")?->delete();
			}
		});
	}

	protected function setUp(): void {
		parent::setUp();
		$this->owner = self::$clients['owner'];
		$this->participant = self::$clients['participant'];
		$this->stranger = self::$clients['stranger'];
		$this->admin = self::$clients['admin'];
		$this->anonymous = new ApiClient();
		foreach ([$this->owner, $this->participant, $this->stranger, $this->admin, $this->anonymous] as $client) {
			$client->apiVersion = static::API_VERSION;
		}

		try {
			$this->anonymous->webWithoutRequestToken('GET', '/polls');
		} catch (ConnectException $e) {
			$this->fail('No server found at ' . ApiClient::getServerUrl()
				. ". Start it with 'php -S localhost:8080' in the folder of Nextcloud or set POLLS_TEST_URL.");
		}
	}

	protected function tearDown(): void {
		foreach ($this->pollIds as $pollId) {
			// The owner may have been changed
			$this->admin->ocs('DELETE', "/poll/$pollId");
		}
		$this->pollIds = [];
		parent::tearDown();
	}

	/**
	 * Create a private poll of the owner
	 *
	 * @param array $configuration Settings, which differ from the default
	 */
	protected function createPoll(string $type = 'textPoll', array $configuration = []): int {
		$pollId = self::assertCreated($this->owner->ocs('POST', '/poll', ['type' => $type, 'title' => 'Test poll']))['poll']['id'];
		$this->deleteAfterTest($pollId);
		if ($configuration) {
			self::assertOk($this->owner->ocs('PUT', "/poll/$pollId", ['pollConfiguration' => $configuration]));
		}
		return $pollId;
	}

	/**
	 * Clean up a poll, which was not created by createPoll()
	 */
	protected function deleteAfterTest(int $pollId): void {
		$this->pollIds[] = $pollId;
	}

	protected function createOption(int $pollId, string $text = 'Option'): int {
		return self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/option", ['option' => ['text' => $text]]))['option']['id'];
	}

	/**
	 * @return string Token of the share
	 */
	protected function invite(int $pollId, ApiClient $client): string {
		return self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/share/user", ['userId' => $client->userId]))['share']['token'];
	}

	/**
	 * @return array The comment
	 */
	protected function addComment(int $pollId, ApiClient $client, string $comment = 'Hello', bool $confidential = false): array {
		$response = $client->ocs('POST', "/poll/$pollId/comment", ['comment' => $comment, 'confidential' => $confidential]);
		return self::assertSuccess($response, static::API_VERSION === 'v1.0' ? 200 : 201)['comment'];
	}

	protected function createPublicShare(int $pollId): string {
		return self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/share/public"))['share']['token'];
	}

	/**
	 * @return array Payload of the response
	 */
	protected static function assertOk(ApiResponse $response): array {
		return self::assertSuccess($response, 200);
	}

	/**
	 * @return array Payload of the response
	 */
	protected static function assertCreated(ApiResponse $response): array {
		return self::assertSuccess($response, 201);
	}

	/**
	 * @return array Payload of the response
	 */
	protected static function assertSuccess(ApiResponse $response, int $status): array {
		self::assertSame($status, $response->status, (string)$response);
		return $response->data;
	}

	/**
	 * The request was understood, but is not allowed or not possible
	 *
	 * @param int $status Expected status. Version 1.0 of the public API answers nearly all of them with 400.
	 */
	protected static function assertRejected(ApiResponse $response, int $status = 403): void {
		self::assertContains($response->status, static::API_VERSION === 'v1.0' ? [400, $status] : [$status], (string)$response);
	}

	protected static function createUser(string $userId): ApiClient {
		$userManager = Server::get(IUserManager::class);
		// Left over by an aborted run
		$userManager->get($userId)?->delete();
		$password = Server::get(ISecureRandom::class)->generate(20) . 'aA1!';
		$userManager->createUser($userId, $password);
		return new ApiClient($userId, $password);
	}
}
