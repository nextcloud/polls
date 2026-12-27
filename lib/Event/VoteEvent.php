<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Vote;

/**
 * @psalm-suppress UnusedProperty
 */
abstract class VoteEvent extends BaseEvent {
	public const ACTIVITY_TYPE = 'polls_vote';

	public const SET = 'vote_set';
	public const DELETED = 'vote_deleted';
	public const DELETED_ORPHANED = 'vote_deleted_orphaned';

	public function __construct(
		protected Vote $vote,
	) {
		parent::__construct($vote);
		$this->activityObjectType = 'poll';
		$this->vote = $vote;
	}
}
