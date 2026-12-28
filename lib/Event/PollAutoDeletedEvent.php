<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCP\EventDispatcher\Event;

/**
 * A poll was permanently deleted by a background job
 */
class PollAutoDeletedEvent extends Event {
	public const REASON_RETENTION = 'retention time of archived polls expired';
	public const REASON_OWNER_DELETED = 'account of the owner was deleted';

	public function __construct(
		private int $pollId,
		private string $pollOwner,
		private string $reason,
	) {
		parent::__construct();
	}

	public function getPollId(): int {
		return $this->pollId;
	}

	public function getPollOwner(): string {
		return $this->pollOwner;
	}

	/**
	 * @return string one of the REASON_* constants
	 */
	public function getReason(): string {
		return $this->reason;
	}
}
