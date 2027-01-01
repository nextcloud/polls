<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Comment;
use OCA\Polls\Db\Option;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\Vote;
use OCA\Polls\Helper\Anonymity;
use OCA\Polls\Helper\Container;
use OCA\Polls\UserSession;
use OCP\EventDispatcher\Event;

abstract class BaseEvent extends Event {
	// Groups the activities, every type has its own activity setting
	public const ACTIVITY_TYPE = '';

	protected ?string $activityObjectType = 'poll';
	protected ?string $eventId = null;
	protected array $activitySubjectParams = [];
	protected bool $log = true;
	protected Poll $poll;
	protected UserSession $userSession;

	public function __construct(
		protected Poll|Comment|Share|Option|Vote $eventObject,
	) {
		parent::__construct();
		$this->poll = Container::queryPoll($this->getPollId());
		$this->userSession = Container::queryClass(UserSession::class);

		// Default
		$this->activitySubjectParams['poll'] = [
			'type' => 'highlight',
			'id' => (string)$this->eventObject->getPollId(),
			'name' => $this->poll->getTitle(),
			'link' => $this->poll->getVoteUrl(),
		];
	}

	public function getPollId(): int {
		return $this->eventObject->getPollId() ?? 0;
	}

	public function getPollTitle(): string {
		return $this->poll->getTitle();
	}

	public function getPollOwner(): string {
		return $this->poll->getOwner();
	}

	/**
	 * True for locked anonymous polls (anonymous < 0), which stay anonymous
	 * even for the poll owner
	 */
	public function isPollRealAnonymous(): bool {
		return $this->poll->getAnonymous() < 0;
	}

	/**
	 * Nobody must be informed about the actions of participants in locked anonymous polls
	 */
	public function isConfidential(): bool {
		return $this->isPollRealAnonymous()
			&& Anonymity::isParticipantAction((string)$this->eventId, $this->getActor(), $this->getPollOwner());
	}

	public function getActor(): string {
		// empty, if nobody can be named (i.e. background jobs)
		return $this->userSession->getActorId();
	}

	public function getLogId(): string {
		if ($this->log && boolval($this->eventId)) {
			return (string)$this->eventId;
		}
		return '';
	}

	/**
	 * Notifications, which are sent independent of the activity settings
	 *
	 * @return list<array<string, string|int>>
	 */
	public function getNotifications(): array {
		return [];
	}

	public function getActivityObjectType(): ?string {
		return $this->activityObjectType;
	}

	public function getActivityObjectId(): int {
		if ($this->activityObjectType === 'poll') {
			return $this->eventObject->getPollId() ?? 0;
		}
		return $this->eventObject->getId();
	}

	/**
	 * Type of the activity, must match the identifier of an activity setting
	 */
	public function getActivityType(): string {
		return static::ACTIVITY_TYPE;
	}

	/**
	 * Names the particular event of the activity
	 */
	public function getActivitySubject(): ?string {
		return $this->eventId;
	}

	public function getActivitySubjectParams(): array {
		return $this->activitySubjectParams;
	}
}
