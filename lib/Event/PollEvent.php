<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Poll;

abstract class PollEvent extends BaseEvent {
	public const ACTIVITY_TYPE = 'polls_poll';

	public const ADD = 'poll_add';
	public const UPDATE = 'poll_update';
	// Keep the value, it is stored in existing activities
	public const ARCHIVE = 'poll_delete';
	public const RESTORE = 'poll_restore';
	public const EXPIRE = 'poll_expire';
	public const CLOSE = 'poll_closed';
	public const REOPEN = 'poll_reopened';
	public const OWNER_CHANGE = 'poll_change_owner';
	public const OPTION_REORDER = 'poll_option_reorder';

	public function __construct(
		protected Poll $poll,
	) {
		parent::__construct($poll);
		$this->activityObjectType = 'poll';
	}

	/**
	 * Notify somebody about the action of somebody else
	 *
	 * @param string $messageId One of the Notifier::NOTIFY_* constants
	 * @param array<string, string> $parameters Additional parameters
	 * @return list<array<string, string|int>> Empty, if the recipient is the actor
	 */
	protected function createNotifications(string $messageId, string $recipient, array $parameters = []): array {
		if ($recipient === $this->getActor()) {
			return [];
		}

		return [[
			'msgId' => $messageId,
			'objectType' => 'poll',
			'objectValue' => $this->getPollId(),
			'recipient' => $recipient,
			'actor' => $this->getActor(),
			'pollTitle' => $this->getPollTitle(),
			...$parameters,
		]];
	}
}
