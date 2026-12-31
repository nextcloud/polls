<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use Closure;
use InvalidArgumentException;
use JsonSerializable;
use OCA\Polls\Exceptions\AlreadyDeletedException;
use OCA\Polls\Exceptions\EmptyTitleException;
use OCA\Polls\Exceptions\Exception;
use OCA\Polls\Exceptions\InvalidAccessException;
use OCA\Polls\Exceptions\InvalidEmailAddress;
use OCA\Polls\Exceptions\InvalidPollTypeException;
use OCA\Polls\Exceptions\InvalidShareTypeException;
use OCA\Polls\Exceptions\InvalidShowResultsException;
use OCA\Polls\Exceptions\InvalidUsernameException;
use OCA\Polls\Exceptions\TooShortException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Base of the controllers for version 2 of the public API
 *
 * The router only finds controllers directly in this folder, so the version is part of the class names.
 *
 * @psalm-api
 */
class ApiV2BaseOCSController extends OCSController {
	/** Invalid input of the client, the web interface expects other status codes */
	private const BAD_REQUESTS = [
		EmptyTitleException::class,
		InvalidAccessException::class,
		InvalidEmailAddress::class,
		InvalidPollTypeException::class,
		InvalidShareTypeException::class,
		InvalidShowResultsException::class,
		InvalidUsernameException::class,
		TooShortException::class,
	];

	public function __construct(
		string $appName,
		IRequest $request,
		string $corsMethods = 'PUT, POST, GET, DELETE',
		string $corsAllowedHeaders = 'Authorization, Content-Type, Accept',
		int $corsMaxAge = 1728000,
	) {
		parent::__construct($appName, $request, $corsMethods, $corsAllowedHeaders, $corsMaxAge);
	}

	/**
	 * @template TData of array
	 * @template TStatus of Http::STATUS_*
	 * @param Closure(): TData $callback
	 * @param TStatus $successStatus
	 * @return DataResponse<TStatus, TData, array{}>
	 */
	protected function response(Closure $callback, int $successStatus = Http::STATUS_OK): DataResponse {
		try {
			return new DataResponse($callback(), $successStatus);
		} catch (DoesNotExistException $e) {
			// The original message contains the database query
			throw new OCSNotFoundException('Not found');
		} catch (InvalidArgumentException $e) {
			throw new OCSBadRequestException($e->getMessage());
		} catch (Exception $e) {
			$status = $this->getErrorStatus($e);
			throw match ($status) {
				Http::STATUS_BAD_REQUEST => new OCSBadRequestException($e->getMessage()),
				Http::STATUS_FORBIDDEN => new OCSForbiddenException($e->getMessage()),
				Http::STATUS_NOT_FOUND => new OCSNotFoundException($e->getMessage()),
				default => new OCSException($e->getMessage(), $status),
			};
		}
	}

	/**
	 * @param array<array-key, JsonSerializable> $items
	 * @return list<mixed>
	 */
	protected function serializeList(array $items): array {
		return array_values(array_map(static fn (JsonSerializable $item): mixed => $item->jsonSerialize(), $items));
	}

	private function getErrorStatus(Exception $e): int {
		if (in_array($e::class, self::BAD_REQUESTS, true)) {
			return Http::STATUS_BAD_REQUEST;
		}
		if ($e instanceof AlreadyDeletedException) {
			return Http::STATUS_NOT_FOUND;
		}
		// Some exceptions are no errors for the web interface, but an error must not be reported as success
		return $e->getStatus() < Http::STATUS_MULTIPLE_CHOICES ? Http::STATUS_INTERNAL_SERVER_ERROR : $e->getStatus();
	}
}
