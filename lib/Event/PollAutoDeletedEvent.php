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
	// Has its own activity setting
	public const ACTIVITY_TYPE = 'polls_auto_deleted';
	public const AUTO_DELETE = 'poll_auto_delete';

	public const REASON_RETENTION = 'retention time of archived polls expired';
	public const REASON_OWNER_DELETED = 'account of the owner was deleted';

	public function __construct(
		private int $pollId,
		private string $pollOwner,
		private string $pollTitle,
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

	public function getPollTitle(): string {
		return $this->pollTitle;
	}

	/**
	 * @return string one of the REASON_* constants
	 */
	public function getReason(): string {
		return $this->reason;
	}
}
