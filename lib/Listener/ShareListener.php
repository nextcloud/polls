<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Listener;

use OCA\Polls\AuditLog\Operation;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\Watch;
use OCA\Polls\Event\ShareAutoCreateEvent;
use OCA\Polls\Event\ShareCreateEvent;
use OCA\Polls\Event\ShareDeletedEvent;
use OCA\Polls\Event\ShareEvent;
use OCA\Polls\Event\ShareLockedEvent;
use OCA\Polls\Event\ShareRegistrationEvent;
use OCA\Polls\Event\ShareTypeChangedEvent;
use OCA\Polls\Exceptions\InvalidClassException;

class ShareListener extends BaseListener {
	protected const WATCH_TABLES = [
		Watch::OBJECT_SHARES,
		Watch::OBJECT_POLLS,
		Watch::OBJECT_VOTES,
		Watch::OBJECT_OPTIONS,
		Watch::OBJECT_COMMENTS
	];

	protected function checkClass() : void {
		if (!($this->event instanceof ShareEvent)) {
			throw new InvalidClassException;
		}
	}

	protected function addAudit() : void {
		if (!($this->event instanceof ShareEvent)) {
			return;
		}
		$share = $this->event->getShare();

		if ($this->event instanceof ShareCreateEvent) {
			$this->auditManager->log(
				Operation::ShareCreated,
				'Share %s of type %s for %s was created in poll %s by %s',
				['shareId' => $share->getId(), 'shareType' => $share->getStoredType(), 'userId' => $this->getSharee($share), 'pollId' => $share->getPollId(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof ShareAutoCreateEvent || $this->event instanceof ShareRegistrationEvent) {
			// Users and guests get a personal share, when they enter a poll via a public share
			if ($this->event->isPollRealAnonymous()) {
				// neither name participants nor reveal the time of their actions
				return;
			}
			$this->auditManager->log(
				Operation::ShareCreated,
				'Share %s of type %s for %s was created in poll %s via public share %s by %s',
				['shareId' => $share->getId(), 'shareType' => $share->getStoredType(), 'userId' => $share->getUserId(), 'pollId' => $share->getPollId(), 'publicShareId' => $this->event->getPublicShareId(), 'actor' => $this->auditManager->getActor($share->getUserId())],
			);
		} elseif ($this->event instanceof ShareDeletedEvent) {
			// the event is used for restored shares as well
			$this->auditManager->log(
				$share->getDeleted() ? Operation::ShareDeleted : Operation::ShareRestored,
				$share->getDeleted()
					? 'Share %s of type %s for %s in poll %s was deleted by %s'
					: 'Share %s of type %s for %s in poll %s was restored by %s',
				['shareId' => $share->getId(), 'shareType' => $share->getStoredType(), 'userId' => $this->getSharee($share), 'pollId' => $share->getPollId(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof ShareLockedEvent) {
			// the event is used for unlocked shares as well
			$this->auditManager->log(
				$share->getLocked() ? Operation::ShareLocked : Operation::ShareUnlocked,
				$share->getLocked()
					? 'Share %s of type %s for %s in poll %s was locked by %s'
					: 'Share %s of type %s for %s in poll %s was unlocked by %s',
				['shareId' => $share->getId(), 'shareType' => $share->getStoredType(), 'userId' => $this->getSharee($share), 'pollId' => $share->getPollId(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof ShareTypeChangedEvent) {
			$this->auditManager->log(
				Operation::ShareRoleChanged,
				'Share %s of user %s in poll %s was changed to type %s by %s',
				['shareId' => $share->getId(), 'userId' => $share->getUserId(), 'pollId' => $share->getPollId(), 'type' => $share->getStoredType(), 'actor' => $this->auditManager->getActor()],
			);
		}
	}

	/**
	 * The user id of a public share is its token, which grants access to the poll and must not be logged
	 */
	private function getSharee(Share $share) : string {
		return $share->getType() === Share::TYPE_PUBLIC ? '[public]' : $share->getUserId();
	}
}
