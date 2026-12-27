<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\AuditLog;

use OCA\Polls\AuditLog\AuditManager;
use OCA\Polls\UserSession;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditManagerTest extends TestCase {
	public static function actorProvider(): array {
		return [
			'account' => ['alice', true, 'alice'],
			'share user' => ['ex_1', false, '[share] ex_1'],
			'nobody' => ['', false, '[unknown]'],
			'occ' => ['[console]', false, '[console]'],
			'background job' => ['', false, '[cron]', '', true],
			'manually started job' => ['admin', true, 'admin', '', true],
			'registering guest' => ['', false, '[share] ex_2', 'ex_2'],
			'registering account' => ['alice', true, 'alice', 'alice'],
		];
	}

	#[DataProvider('actorProvider')]
	public function testActorIsNamed(string $actorId, bool $isLoggedIn, string $expected, string $guestId = '', bool $isCronJob = false): void {
		$userSession = $this->createMock(UserSession::class);
		$userSession->method('getActorId')->willReturn($actorId);
		$userSession->method('getIsLoggedIn')->willReturn($isLoggedIn);
		$userSession->method('getIsCronJob')->willReturn($isCronJob);
		$auditManager = new AuditManager($this->createMock(IEventDispatcher::class), $userSession);

		$this->assertSame($expected, $auditManager->getActor($guestId));
	}
}
