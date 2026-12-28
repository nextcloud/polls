<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Exceptions;

use OCP\AppFramework\Http;

class InvalidSettingsException extends Exception {
	/**
	 * @param string[] $errors Expected values by the name of the invalid setting
	 */
	public function __construct(array $errors) {
		$details = array_map(
			static fn (string $key, string $expected): string => $key . ' (' . $expected . ' expected)',
			array_keys($errors),
			$errors,
		);
		parent::__construct('Invalid settings: ' . implode(', ', $details), Http::STATUS_BAD_REQUEST);
	}
}
