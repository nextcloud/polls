<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Http;

use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;

/**
 * Compares responses of the public API with the published specification
 */
class OpenApiSpecification {
	private const FILE = __DIR__ . '/../../../openapi-full.json';
	private const URI = 'file://openapi-full.json';

	private static ?self $instance = null;
	private stdClass $specification;
	private SchemaStorage $schemaStorage;

	private function __construct() {
		$this->specification = json_decode(file_get_contents(self::FILE), flags: JSON_THROW_ON_ERROR);
		$schemas = json_decode(file_get_contents(self::FILE), flags: JSON_THROW_ON_ERROR);
		$this->convertToJsonSchema($schemas);
		$this->schemaStorage = new SchemaStorage();
		$this->schemaStorage->addSchema(self::URI, $schemas);
	}

	public static function getInstance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * @return array<string, array{method: string, path: string, isPublic: bool, isAdmin: bool, isDeprecated: bool}> All documented endpoints
	 */
	public function getEndpoints(): array {
		$endpoints = [];
		foreach (get_object_vars($this->specification->paths) as $path => $operations) {
			foreach (get_object_vars($operations) as $method => $operation) {
				$method = strtoupper($method);
				$endpoints["$method $path"] = [
					'method' => $method,
					'path' => $path,
					'isPublic' => !isset($operation->responses->{'401'}),
					'isAdmin' => ($operation->responses->{'403'}->description ?? '') === 'Logged in account must be an admin',
					'isDeprecated' => $operation->deprecated ?? false,
				];
			}
		}
		return $endpoints;
	}

	/**
	 * The errors of version 1.0 are not part of the specification, they are only checked for a documented endpoint
	 */
	public function assertValid(string $method, string $url, ApiResponse $response): void {
		$path = $this->findPath($method, $url);
		Assert::assertNotNull($path, "$method $url is not documented in openapi-full.json");

		$operation = $this->specification->paths->{$path}->{strtolower($method)};
		if (!$response->isSuccess() && ($operation->deprecated ?? false)) {
			return;
		}

		$documented = $operation->responses;
		Assert::assertObjectHasProperty(
			(string)$response->status,
			$documented,
			"The status is not documented in openapi-full.json. $response",
		);

		// Not modified, there is no content
		if ($response->body === '') {
			return;
		}

		$pointer = implode('/', array_map(
			static fn (string $key): string => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $key)),
			['paths', $path, strtolower($method), 'responses', (string)$response->status, 'content', 'application/json', 'schema'],
		));
		$data = json_decode($response->body);
		$validator = new Validator(new Factory($this->schemaStorage));
		$validator->validate($data, (object)['$ref' => self::URI . '#/' . $pointer]);

		Assert::assertSame(
			[],
			array_map(static fn (array $error): string => $error['property'] . ': ' . $error['message'], $validator->getErrors()),
			"The response does not match openapi-full.json. $response",
		);
	}

	private function findPath(string $method, string $url): ?string {
		$matches = [];
		foreach ($this->getEndpoints() as $endpoint) {
			$pattern = '#^' . preg_replace('/\\\\{\w+\\\\}/', '[^/]+', preg_quote($endpoint['path'], '#')) . '$#';
			if ($endpoint['method'] === $method && preg_match($pattern, $url)) {
				$matches[substr_count($endpoint['path'], '{')] = $endpoint['path'];
			}
		}
		ksort($matches);

		// Prefer the path with the fewest placeholders
		return reset($matches) ?: null;
	}

	/**
	 * Translate the differences between OpenAPI 3.0 and JSON schema
	 */
	private function convertToJsonSchema(mixed $schema): void {
		if (!is_object($schema) && !is_array($schema)) {
			return;
		}
		foreach ($schema as $child) {
			$this->convertToJsonSchema($child);
		}
		if (!is_object($schema)) {
			return;
		}
		if (get_object_vars($schema) === ['type' => 'object']) {
			// The generator writes 'mixed' this way
			unset($schema->type);
			return;
		}
		// 'nullable' is unknown to JSON schema
		if (($schema->nullable ?? false) !== true) {
			return;
		}
		if (isset($schema->type)) {
			$schema->type = [$schema->type, 'null'];
			return;
		}
		$notNull = clone $schema;
		foreach (array_keys(get_object_vars($schema)) as $key) {
			unset($schema->{$key});
		}
		$schema->anyOf = [$notNull, (object)['type' => 'null']];
	}
}
