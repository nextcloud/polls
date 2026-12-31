<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;

/**
 * Sends requests to the running server, like a browser or an app of a certain user does
 *
 * The responses of the public API are always checked against the published specification.
 */
class ApiClient {
	public const OCS_PATH = '/ocs/v2.php/apps/polls/api/';
	private const WEB_PATH = '/index.php/apps/polls';

	/** Version of the public API */
	public string $apiVersion = 'v2';
	private Client $client;
	private string $requestToken = '';

	/**
	 * @param string $userId Empty: Do not log in, like external participants
	 */
	public function __construct(
		public readonly string $userId = '',
		string $password = '',
	) {
		$this->client = new Client([
			'base_uri' => self::getServerUrl(),
			RequestOptions::AUTH => $userId === '' ? null : [$userId, $password],
			RequestOptions::COOKIES => new CookieJar(),
			RequestOptions::ALLOW_REDIRECTS => false,
			RequestOptions::HTTP_ERRORS => false,
			RequestOptions::TIMEOUT => 60,
		]);
	}

	/**
	 * The workflows start the server at this address. Set POLLS_TEST_URL to use another one.
	 */
	public static function getServerUrl(): string {
		return getenv('POLLS_TEST_URL') ?: 'http://localhost:8080';
	}

	/**
	 * Call the public API
	 *
	 * @param string $path Path relative to the API, i.e. '/polls'
	 */
	public function ocs(string $method, string $path, array $body = []): ApiResponse {
		$url = self::OCS_PATH . $this->apiVersion . $path;
		$response = $this->send($method, $url, $body, ['OCS-APIRequest' => 'true']);
		OpenApiSpecification::getInstance()->assertValid($method, $url, $response);

		return new ApiResponse(
			$response->request,
			$response->status,
			(array)($response->data['ocs']['data'] ?? []),
			$response->body,
		);
	}

	/**
	 * Call the internal API of the web interface
	 *
	 * @param string $path Path relative to the app, i.e. '/polls'
	 */
	public function web(string $method, string $path, array $body = []): ApiResponse {
		return $this->send($method, self::WEB_PATH . $path, $body, ['requesttoken' => $this->getRequestToken()]);
	}

	/**
	 * Call the internal API without the protection against cross-site requests
	 */
	public function webWithoutRequestToken(string $method, string $path, array $body = []): ApiResponse {
		return $this->send($method, self::WEB_PATH . $path, $body);
	}

	private function getRequestToken(): string {
		if ($this->requestToken === '') {
			$this->requestToken = $this->send('GET', '/index.php/csrftoken')->data['token'];
		}
		return $this->requestToken;
	}

	private function send(string $method, string $url, array $body = [], array $headers = []): ApiResponse {
		$options = [RequestOptions::HEADERS => ['Accept' => 'application/json', ...$headers]];
		if ($body) {
			$options[$method === 'GET' ? RequestOptions::QUERY : RequestOptions::JSON] = $body;
		}
		$response = $this->client->request($method, $url, $options);
		$content = (string)$response->getBody();

		return new ApiResponse(
			$method . ' ' . $url,
			$response->getStatusCode(),
			(array)json_decode($content, true),
			$content,
		);
	}
}
