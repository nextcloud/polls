<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Listener;

use OCA\Polls\AuditLog\Operation;
use OCA\Polls\Event\AppSettingsUpdatedEvent;
use OCP\EventDispatcher\Event;

class SettingsListener extends BaseListener {
	public function handle(Event $event) : void {
		// App settings do not belong to a poll, so there is no log, activity or watch entry to write
		$this->event = $event;
		$this->addAudit();
	}

	protected function addAudit() : void {
		if (!($this->event instanceof AppSettingsUpdatedEvent)) {
			return;
		}

		if ($this->event->getRemovedGroup() !== '') {
			$this->auditManager->log(
				Operation::AppSettingsUpdated,
				'Deleted group %s was removed from Polls app settings (%s) by %s',
				[
					'group' => $this->event->getRemovedGroup(),
					'changedKeys' => implode(', ', $this->event->getChangedKeys()),
					'actor' => $this->auditManager->getActor(),
				],
			);
			return;
		}

		$this->auditManager->log(
			Operation::AppSettingsUpdated,
			'Polls app settings (%s) were changed by %s',
			['changedKeys' => implode(', ', $this->event->getChangedKeys()), 'actor' => $this->auditManager->getActor()],
		);
	}
}
