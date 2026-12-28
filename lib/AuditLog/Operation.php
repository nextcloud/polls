<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

enum Operation: string {
	case PollArchived = 'polls.poll.archived';
	case PollRestored = 'polls.poll.restored';
	case PollDeleted = 'polls.poll.deleted';
	case PollOwnerChanged = 'polls.poll.owner_changed';
	case ShareCreated = 'polls.share.created';
	case ShareDeleted = 'polls.share.deleted';
	case ShareRestored = 'polls.share.restored';
	case ShareLocked = 'polls.share.locked';
	case ShareUnlocked = 'polls.share.unlocked';
	case ShareRoleChanged = 'polls.share.role_changed';
	case VotesDeleted = 'polls.votes.deleted';
	case AppSettingsUpdated = 'polls.app_settings.updated';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
