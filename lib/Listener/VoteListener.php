<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Listener;

use OCA\Polls\AuditLog\Operation;
use OCA\Polls\Db\Watch;
use OCA\Polls\Event\VoteEvent;
use OCA\Polls\Event\VotesDeletedEvent;
use OCA\Polls\Exceptions\InvalidClassException;

class VoteListener extends BaseListener {
	protected const WATCH_TABLES = [
		Watch::OBJECT_VOTES,
		Watch::OBJECT_OPTIONS,
	];

	protected function addAudit() : void {
		if (!($this->event instanceof VotesDeletedEvent) || $this->event->getActor() === $this->event->getParticipantId()) {
			// participants may delete their own votes
			return;
		}
		if ($this->event->isOrphanedOnly()) {
			// only a cleanup, votes without an option do not affect the result
			return;
		}
		if ($this->event->isPollRealAnonymous()) {
			// neither name participants nor reveal the time of their actions
			return;
		}
		$this->auditManager->log(
			Operation::VotesDeleted,
			'Votes of user %s were deleted from poll %s by %s',
			['userId' => $this->event->getParticipantId(), 'pollId' => $this->event->getPollId(), 'actor' => $this->auditManager->getActor()],
		);
	}

	protected function checkClass() : void {
		if (!($this->event instanceof VoteEvent)) {
			throw new InvalidClassException;
		}
	}

	/**
	 * Do not publish vote activities for locked anonymous polls.
	 * The activity names the voter and is delivered to the poll owner, who could
	 * then match it against the changing results and de-anonymize the vote.
	 * Regular anonymous polls are only anonymous towards participants; the owner
	 * may see who voted there, so their activities are kept.
	 * See https://github.com/nextcloud/polls/issues/5192
	 */
	protected function addActivity() : void {
		if ($this->event instanceof VoteEvent && $this->event->isPollRealAnonymous()) {
			return;
		}
		parent::addActivity();
	}
}
