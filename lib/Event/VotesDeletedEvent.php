<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Vote;

/**
 * All votes or only the orphaned votes of a participant were deleted from a poll
 */
class VotesDeletedEvent extends VoteEvent {
	public function __construct(int $pollId, string $userId) {
		// The deleted votes are gone, use a placeholder carrying the poll and the participant
		$vote = new Vote();
		$vote->setPollId($pollId);
		$vote->setUserId($userId);
		parent::__construct($vote);
		// no mail notifications for deleted votes
		$this->log = false;
		$this->eventId = self::DELETED;
	}
}
