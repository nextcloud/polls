<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Model\User\Console;
use OCA\Polls\Service\NotificationService;
use OCA\Polls\UserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class NotificationServiceTest extends TestCase {
	public function testInvitationNamesTheInvitingUser(): void {
		$this->assertSame('inviter', $this->getInvitationParameters('inviter')['actor']);
	}

	public function testInvitationByOccNamesTheConsole(): void {
		$this->assertSame(Console::ID, $this->getInvitationParameters(Console::ID)['actor']);
	}

	private function getInvitationParameters(string $actorId): array {
		$userSession = $this->createMock(UserSession::class);
		$userSession->method('getActorId')->willReturn($actorId);

		$sent = null;
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn(Server::get(IManager::class)->createNotification());
		$manager->expects($this->once())
			->method('notify')
			->willReturnCallback(function (INotification $notification) use (&$sent): void {
				$sent = $notification;
			});

		(new NotificationService($manager, $userSession))->sendInvitation(1, 'recipient');
		return $sent->getSubjectParameters();
	}
}
