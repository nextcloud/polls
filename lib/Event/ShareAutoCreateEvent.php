<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Share;

/**
 * A logged in user was automatically registered via a public share and got a personal share
 */
class ShareAutoCreateEvent extends ShareEvent {
	public function __construct(
		protected Share $share,
		private int $publicShareId,
	) {
		parent::__construct($share);
		$this->eventId = self::AUTO_ADD;
	}

	/**
	 * Id of the public share, which was used to get access
	 */
	public function getPublicShareId(): int {
		return $this->publicShareId;
	}
}
