<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Web;

use OCA\Polls\Tests\Integration\IntegrationTestCase;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use ReflectionClass;
use ReflectionMethod;

class AccessTest extends IntegrationTestCase {
	/**
	 * @dataProvider protectedRoutes
	 */
	public function testLoginIsRequired(string $method, string $path): void {
		$response = $this->anonymous->web($method, $path);

		self::assertSame(401, $response->status, (string)$response);
	}

	/**
	 * @dataProvider adminRoutes
	 */
	public function testAdminIsRequired(string $method, string $path): void {
		$response = $this->stranger->web($method, $path);

		self::assertSame(403, $response->status, (string)$response);
	}

	/**
	 * @dataProvider changingRoutes
	 */
	public function testRequestTokenIsRequired(string $method, string $path): void {
		$response = $this->owner->webWithoutRequestToken($method, $path);

		self::assertSame(412, $response->status, (string)$response);
	}

	public static function protectedRoutes(): array {
		return self::getRoutes(static fn (ReflectionMethod $method): bool => !$method->getAttributes(PublicPage::class));
	}

	public static function adminRoutes(): array {
		return self::getRoutes(static fn (ReflectionMethod $method): bool => !$method->getAttributes(PublicPage::class)
			&& !$method->getAttributes(NoAdminRequired::class));
	}

	/**
	 * Routes, which change something
	 */
	public static function changingRoutes(): array {
		return array_filter(
			self::getRoutes(static fn (ReflectionMethod $method): bool => !$method->getAttributes(PublicPage::class)
				&& !$method->getAttributes(NoCSRFRequired::class)
				&& $method->getAttributes(NoAdminRequired::class)),
			static fn (array $route): bool => $route[0] !== 'GET',
		);
	}

	/**
	 * All routes of the internal API, with a value for every placeholder
	 */
	private static function getRoutes(callable $filter): array {
		$routes = [];
		foreach (glob(__DIR__ . '/../../../lib/Controller/*Controller.php') as $file) {
			$class = new ReflectionClass('OCA\\Polls\\Controller\\' . basename($file, '.php'));
			foreach ($class->getMethods() as $method) {
				foreach ($method->getAttributes(FrontpageRoute::class) as $attribute) {
					if ($filter($method)) {
						$route = $attribute->newInstance()->toArray();
						$routes["$route[verb] $route[url]"] = [$route['verb'], preg_replace('/{\w+}/', '1', $route['url'])];
					}
				}
			}
		}
		return $routes;
	}
}
