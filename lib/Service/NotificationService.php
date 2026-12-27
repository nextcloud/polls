<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Service;

use DateTime;
use OCA\Polls\AppInfo\Application;
use OCA\Polls\Notification\Notifier;
use OCA\Polls\UserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

class NotificationService {
	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected IManager $notificationManager,
		protected UserSession $userSession,
	) {
	}

	public function removeNotification(INotification $notification): void {
		$this->notificationManager->markProcessed($notification);
	}

	/**
	 * Remove all notifications for a specific poll and the current user.
	 *
	 * @param int $pollId The ID of the poll for which notifications should be removed.
	 */
	public function removeNotificationsForPoll(int $pollId): void {
		$notification = $this->notificationManager->createNotification();

		$notification->setApp(Application::APP_ID)
			->setObject('poll', strval($pollId));

		if (!$this->userSession->getIsLoggedIn()) {
			return;
		}

		$notification->setUser($this->userSession->getCurrentUserId());

		$this->notificationManager->markProcessed($notification);
	}

	public function sendInvitation(int $pollId, string $recipient): void {
		$params = [
			'pollId' => $pollId,
			'recipient' => $recipient,
			'actor' => $this->userSession->getActorId(),
		];

		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($recipient)
			->setDateTime(new DateTime())
			->setObject('poll', strval($pollId))
			->setSubject(Notifier::NOTIFY_INVITATION, $params);
		$this->notificationManager->notify($notification);
	}

	public function createNotification(array $params = []): void {
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($params['recipient'])
			->setDateTime(new DateTime())
			->setObject($params['objectType'], strval($params['objectValue']))
			->setSubject($params['msgId'], $params);
		$this->notificationManager->notify($notification);
	}
}
