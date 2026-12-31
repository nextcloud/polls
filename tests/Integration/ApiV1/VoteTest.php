<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\ApiV1;

use OCA\Polls\Tests\Integration\Api\VoteTest as VoteV2Test;

/**
 * Version 1.0 is deprecated, remove the folder together with it
 */
class VoteTest extends VoteV2Test {
	protected const API_VERSION = 'v1.0';

	protected function getVoterIds(array $result): array {
		return array_column(array_column($result['votes'], 'user'), 'id');
	}
}
