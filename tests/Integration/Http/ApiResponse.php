<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\Http;

/**
 * Response of a request to the running server
 */
class ApiResponse {
	/**
	 * @param array<array-key, mixed> $data Payload, for OCS requests without the OCS envelope
	 */
	public function __construct(
		public readonly string $request,
		public readonly int $status,
		public readonly array $data,
		public readonly string $body,
	) {
	}

	public function isSuccess(): bool {
		return $this->status >= 200 && $this->status < 300;
	}

	public function __toString(): string {
		return $this->request . ' answered ' . $this->status . ': ' . mb_substr($this->body, 0, 1000);
	}
}
