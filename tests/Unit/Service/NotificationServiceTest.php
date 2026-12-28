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
use OCP\IConfig;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationServiceTest extends TestCase {
	public function testInvitationNamesTheInvitingUser(): void {
		$this->assertSame('inviter', $this->getInvitationParameters('inviter')['actor']);
	}

	public function testInvitationByOccNamesTheConsole(): void {
		$this->assertSame(Console::ID, $this->getInvitationParameters(Console::ID)['actor']);
	}

	public static function invitationSettingProvider(): array {
		return [
			'default' => [null, null, true],
			'disabled by user' => [null, '0', false],
			'disabled by admin' => ['0', null, false],
			'disabled by admin, enabled by user' => ['0', '1', true],
		];
	}

	#[DataProvider('invitationSettingProvider')]
	public function testInvitationRespectsActivitySettings(?string $adminValue, ?string $userValue, bool $expected): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			fn (string $app, string $key, string $default) => $adminValue ?? $default
		);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default) => $userValue ?? $default
		);
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn(Server::get(IManager::class)->createNotification());
		$manager->expects($expected ? $this->once() : $this->never())->method('notify');

		(new NotificationService($manager, $this->createMock(UserSession::class), $config))->sendInvitation(1, 'recipient');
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

		(new NotificationService($manager, $userSession, Server::get(IConfig::class)))->sendInvitation(1, 'recipient');
		return $sent->getSubjectParameters();
	}
}
