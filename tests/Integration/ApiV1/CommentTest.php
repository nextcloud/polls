<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Integration\ApiV1;

use OCA\Polls\Tests\Integration\Api\CommentTest as CommentV2Test;

/**
 * Version 1.0 is deprecated, remove the folder together with it
 */
class CommentTest extends CommentV2Test {
	protected const API_VERSION = 'v1.0';
	protected const RESTORE_METHOD = 'POST';
}
