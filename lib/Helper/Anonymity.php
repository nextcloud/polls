<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Helper;

use OCA\Polls\Event\CommentEvent;
use OCA\Polls\Event\OptionEvent;
use OCA\Polls\Event\ShareEvent;
use OCA\Polls\Event\VoteEvent;

/**
 * Reports about the actions of participants can de-anonymize them, even without a name,
 * since the time of the action can be matched against the changing results.
 * - anonymous polls: only the owner gets informed
 * - locked anonymous polls: nobody gets informed
 * See https://github.com/nextcloud/polls/issues/5192
 */
abstract class Anonymity {
	/**
	 * @param int $anonymous Anonymous setting of the poll, negative if locked
	 */
	public static function mayBeInformed(string $userId, string $eventId, string $actor, string $pollOwner, int $anonymous): bool {
		if ($anonymous === 0 || !self::isParticipantAction($eventId, $actor, $pollOwner)) {
			return true;
		}
		return $anonymous > 0 && $userId === $pollOwner;
	}

	public static function isParticipantAction(string $eventId, string $actor, string $pollOwner): bool {
		return match ($eventId) {
			VoteEvent::SET,
			VoteEvent::DELETED,
			VoteEvent::DELETED_ORPHANED,
			CommentEvent::ADD,
			CommentEvent::DELETE,
			CommentEvent::RESTORE,
			ShareEvent::AUTO_ADD,
			ShareEvent::REGISTRATION,
			ShareEvent::CHANGE_EMAIL,
			ShareEvent::CHANGE_DISPLAY_NAME => true,
			// Options can be proposed by participants
			OptionEvent::ADD,
			OptionEvent::UPDATE,
			OptionEvent::DELETE,
			OptionEvent::RESTORE => $actor !== $pollOwner,
			default => false,
		};
	}
}
