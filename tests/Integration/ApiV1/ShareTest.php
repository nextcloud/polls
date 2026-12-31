<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\ApiV1;

use OCA\Polls\Tests\Integration\Api\ShareTest as ShareV2Test;
use OCA\Polls\Tests\Integration\Http\ApiResponse;

/**
 * Version 1.0 is deprecated, remove the folder together with it
 */
class ShareTest extends ShareV2Test {
	protected const API_VERSION = 'v1.0';

	protected function setEmailAddress(string $token, string $emailAddress): ApiResponse {
		return $this->anonymous->ocs('PUT', "/s/$token/email/$emailAddress");
	}
}
