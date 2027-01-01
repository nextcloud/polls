<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Listener;

use OCA\Polls\AuditLog\Operation;
use OCA\Polls\Cron\OwnerMailJob;
use OCA\Polls\Db\Watch;
use OCA\Polls\Event\PollArchivedEvent;
use OCA\Polls\Event\PollAutoDeletedEvent;
use OCA\Polls\Event\PollDeletedEvent;
use OCA\Polls\Event\PollEvent;
use OCA\Polls\Event\PollOwnerChangeEvent;
use OCA\Polls\Event\PollRestoredEvent;
use OCA\Polls\Exceptions\InvalidClassException;
use OCA\Polls\Model\Mail\OwnerMail;
use OCP\EventDispatcher\Event;

class PollListener extends BaseListener {
	// Simulate vote and option change due to possible configuration changes
	protected const WATCH_TABLES = [
		Watch::OBJECT_POLLS,
		Watch::OBJECT_VOTES,
		Watch::OBJECT_OPTIONS,
	];

	public function handle(Event $event) : void {
		if ($event instanceof PollDeletedEvent || $event instanceof PollAutoDeletedEvent) {
			// The poll is already gone. Log, watch and regular activity entries
			// reference the poll and can't be written anymore
			$this->event = $event;
			$this->addAudit();
			$this->createNotification();
			if ($event instanceof PollAutoDeletedEvent && $event->getReason() === PollAutoDeletedEvent::REASON_RETENTION) {
				$this->activityService->addAutoDeletedActivity($event);
			}
			return;
		}
		parent::handle($event);
	}

	protected function checkClass() : void {
		if (!($this->event instanceof PollEvent)) {
			throw new InvalidClassException;
		}
	}

	protected function addAudit() : void {
		if ($this->event instanceof PollDeletedEvent) {
			$this->auditManager->log(
				Operation::PollDeleted,
				'Poll %s of user %s was deleted by %s',
				['pollId' => $this->event->getPollId(), 'owner' => $this->event->getPollOwner(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof PollAutoDeletedEvent) {
			$this->auditManager->log(
				Operation::PollDeleted,
				'Poll %s of user %s was deleted by %s via background job (%s)',
				['pollId' => $this->event->getPollId(), 'owner' => $this->event->getPollOwner(), 'actor' => $this->auditManager->getActor(), 'reason' => $this->event->getReason()],
			);
		} elseif ($this->event instanceof PollArchivedEvent) {
			$this->auditManager->log(
				Operation::PollArchived,
				'Poll %s of user %s was archived by %s',
				['pollId' => $this->event->getPollId(), 'owner' => $this->event->getPollOwner(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof PollRestoredEvent) {
			$this->auditManager->log(
				Operation::PollRestored,
				'Poll %s of user %s was restored by %s',
				['pollId' => $this->event->getPollId(), 'owner' => $this->event->getPollOwner(), 'actor' => $this->auditManager->getActor()],
			);
		} elseif ($this->event instanceof PollOwnerChangeEvent) {
			$this->auditManager->log(
				Operation::PollOwnerChanged,
				'Ownership of poll %s was transferred from %s to %s by %s',
				['pollId' => $this->event->getPollId(), 'previousOwner' => $this->event->getOldOwner(), 'newOwner' => $this->event->getNewOwner(), 'actor' => $this->auditManager->getActor()],
			);
		}
	}

	protected function createNotification() : void {
		if (!($this->event instanceof PollEvent)) {
			return;
		}
		foreach ($this->event->getNotifications() as $notification) {
			$this->notificationService->createNotification($notification);

			// Losing a poll is too important to rely on notifications only
			if (in_array($notification['msgId'], OwnerMail::MESSAGE_IDS, true)) {
				$this->jobList->add(OwnerMailJob::class, $notification);
			}
		}
	}
}
