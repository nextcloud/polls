<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Poll;
use OCA\Polls\Notification\Notifier;

class PollOwnerChangeEvent extends PollEvent {
	public function __construct(
		protected Poll $poll,
		protected string $oldOwner,
		protected string $newOwner,
	) {
		parent::__construct($poll);
		$this->eventId = self::OWNER_CHANGE;
	}

	public function getOldOwner(): string {
		return $this->oldOwner;
	}

	public function getNewOwner(): string {
		return $this->newOwner;
	}

	public function getNotifications(): array {
		if ($this->oldOwner === $this->newOwner) {
			return [];
		}

		$messageId = $this->newOwner === $this->getActor()
			? Notifier::NOTIFY_POLL_TAKEOVER
			: Notifier::NOTIFY_POLL_CHANGED_OWNER;

		return [
			...$this->createNotifications($messageId, $this->oldOwner, ['newOwner' => $this->newOwner]),
			...$this->createNotifications(Notifier::NOTIFY_POLL_RECEIVED, $this->newOwner),
		];
	}
}
