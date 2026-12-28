<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\AuditLog;

use OCA\Polls\Model\User\Console;
use OCA\Polls\UserSession;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Writes entries to the audit log
 * The listeners define, which events are logged. See BaseListener::addAudit()
 */
class AuditManager {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IEventDispatcher $eventDispatcher,
		private UserSession $userSession,
	) {
	}

	/**
	 * @param array<string, string|int|null> $parameters named parameters in the order of their placeholders in $message
	 */
	public function log(Operation $operation, string $message, array $parameters): void {
		$this->eventDispatcher->dispatchTyped($operation->event($message, $parameters));
	}

	/**
	 * Name who performed the action
	 *
	 * An unknown actor has to be recognizable in the audit log and must not be attributed to someone else.
	 * Brackets are not allowed in user ids, so the markers can't be mistaken for an account.
	 *
	 * @param string $guestId id of a guest, whose session still belongs to the public share
	 */
	public function getActor(string $guestId = ''): string {
		if ($guestId !== '' && !$this->userSession->getIsLoggedIn()) {
			return '[share] ' . $guestId;
		}

		// Background jobs started manually are attributed to the logged in admin
		if ($this->userSession->getIsCronJob() && !$this->userSession->getIsLoggedIn()) {
			return '[cron]';
		}

		$actorId = $this->userSession->getActorId();
		if ($actorId === '') {
			return '[unknown]';
		}
		if ($actorId === Console::ID || $this->userSession->getIsLoggedIn()) {
			return $actorId;
		}
		return '[share] ' . $actorId;
	}
}
