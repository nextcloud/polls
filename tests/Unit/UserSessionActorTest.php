<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit;

use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Model\User\Console;
use OCA\Polls\UserSession;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class UserSessionActorTest extends TestCase {
	public function testLoggedInUserIsActor(): void {
		$this->assertSame('alice', $this->getActorId('alice'));
	}

	public function testRegisteredGuestIsActor(): void {
		$this->assertSame('ex_guest', $this->getActorId(null, $this->share(Share::TYPE_EXTERNAL, 'ex_guest')));
	}

	/**
	 * The user id of a public share is its token
	 */
	public function testTokenOfPublicShareIsNotDisclosed(): void {
		$this->assertSame('', $this->getActorId(null, $this->share(Share::TYPE_PUBLIC, 'secretToken')));
	}

	public function testMissingSessionHasNoActor(): void {
		$this->assertSame('', $this->getActorId(null));
	}

	public function testBackgroundJobHasNoActor(): void {
		$this->assertSame('', $this->getActorId(null, null, true));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testOccIsNamedAsConsole(): void {
		define('OC_CONSOLE', 1);
		$this->assertSame(Console::ID, $this->getActorId(null));
		// background job executed by occ
		$this->assertSame('', $this->getActorId(null, null, true));
	}

	private function share(string $type, string $userId): Share {
		$share = new Share();
		$share->setType($type);
		$share->setUserId($userId);
		$share->setDisplayName('Guest');
		$share->setEmailAddress('');
		return $share;
	}

	private function getActorId(?string $accountId, ?Share $share = null, bool $isCron = false): string {
		$account = null;
		if ($accountId !== null) {
			$account = $this->createMock(IUser::class);
			$account->method('getUID')->willReturn($accountId);
		}
		$accountSession = $this->createMock(IUserSession::class);
		$accountSession->method('isLoggedIn')->willReturn($account !== null);
		$accountSession->method('getUser')->willReturn($account);

		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(
			static fn (string $key): mixed => $key === UserSession::SESSION_KEY_CRON_JOB ? $isCron : null
		);

		$shareMapper = $this->createMock(ShareMapper::class);
		if ($share === null) {
			$shareMapper->method('findByToken')->willThrowException(new DoesNotExistException(''));
		} else {
			$shareMapper->method('findByToken')->willReturn($share);
		}

		return (new UserSession($session, $accountSession, $this->createMock(UserMapper::class), $shareMapper, new Share()))->getActorId();
	}
}
