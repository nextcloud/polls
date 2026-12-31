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
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests, which send requests to a running server
 *
 * The test process only creates the accounts, everything else has to be done by requests.
 */
abstract class IntegrationTestCase extends TestCase {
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

	protected function createPublicShare(int $pollId): string {
		return self::assertCreated($this->owner->ocs('POST', "/poll/$pollId/share/public"))['share']['token'];
	}

	/**
	 * @return array Payload of the response
	 */
	protected static function assertOk(ApiResponse $response): array {
		self::assertSame(200, $response->status, (string)$response);
		return $response->data;
	}

	/**
	 * @return array Payload of the response
	 */
	protected static function assertCreated(ApiResponse $response): array {
		self::assertSame(201, $response->status, (string)$response);
		return $response->data;
	}

	/**
	 * The request was understood, but is not allowed or not possible
	 */
	protected static function assertRejected(ApiResponse $response): void {
		self::assertContains($response->status, [400, 401, 403, 404, 409], (string)$response);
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
