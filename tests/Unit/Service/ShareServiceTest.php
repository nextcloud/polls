<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Event\ShareAutoCreateEvent;
use OCA\Polls\Event\ShareCreateEvent;
use OCA\Polls\Event\ShareTypeChangedEvent;
use OCA\Polls\Exceptions\InvalidShareTypeException;
use OCA\Polls\Model\Settings\SystemSettings;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCA\Polls\Tests\Unit\RecordsEvents;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\DB\Exception;
use OCP\ISession;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

class ShareServiceTest extends UnitTestCase {
	use RecordsAuditEvents;
	use RecordsEvents;

	private ShareService $shareService;
	private ShareMapper $shareMapper;
	private PollMapper $pollMapper;
	private ISession $session;
	private UserSession $userSession;
	private SystemSettings $originalSystemSettings;

	private Poll $poll;
	private ?Poll $foreignPoll = null;
	private Share $userShare;

	protected function setUp(): void {
		parent::setUp();

		// Save the real SystemSettings and replace it with a permissive mock so
		// that PERMISSION_SHARE_ADD / PERMISSION_SHARE_ADD_EXTERNAL are not
		// blocked by core IAppConfig group-restriction settings in the CI env.
		$this->originalSystemSettings = Server::get(SystemSettings::class);
		$settingsMock = $this->createMock(SystemSettings::class);
		$settingsMock->method('getShareCreateAllowed')->willReturn(true);
		$settingsMock->method('getExternalShareCreationAllowed')->willReturn(true);
		\OC::$server->registerService(SystemSettings::class, fn () => $settingsMock);

		$this->session = Server::get(ISession::class);
		$this->userSession = Server::get(UserSession::class);
		$this->shareService = Server::get(ShareService::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->pollMapper = Server::get(PollMapper::class);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$this->poll = $this->pollMapper->insert($poll);

		// Pre-create a TYPE_USER share for admin.
		// Also used to establish a proper logged-in session so that
		// UserSession::getIsLoggedIn() returns true (required for PERMISSION_SHARE_ADD).
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($this->poll->getId());
		$share->setType(Share::TYPE_USER);
		$share->setUserId('admin');
		$this->userShare = $this->shareMapper->insert($share);

		$this->login();
	}

	protected function tearDown(): void {
		parent::tearDown();
		// Shares cascade-delete with the poll
		try {
			$this->pollMapper->delete($this->poll);
			if ($this->foreignPoll !== null) {
				$this->pollMapper->delete($this->foreignPoll);
			}
		} catch (\Exception) {
		}
		// Restore the real SystemSettings so other test classes are unaffected
		$original = $this->originalSystemSettings;
		\OC::$server->registerService(SystemSettings::class, fn () => $original);
	}

	private function login(): void {
		$this->userSession->cleanSession();
		// Set the core Nextcloud user session so IUserSession::isLoggedIn() returns true
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));
		$this->session->set(UserSession::SESSION_KEY_SHARE_TOKEN, $this->userShare->getToken());
	}

	// --- add ---

	public function testAddPublicShareCreatesShare(): void {
		$share = $this->shareService->add($this->poll->getId(), Share::TYPE_PUBLIC);
		$this->assertInstanceOf(Share::class, $share);
		$this->assertSame(Share::TYPE_PUBLIC, $share->getType());
		$this->assertSame($this->poll->getId(), $share->getPollId());
		$this->assertNotEmpty($share->getToken());
	}

	public function testAddEmailShareCreatesShare(): void {
		$share = $this->shareService->add(
			$this->poll->getId(),
			Share::TYPE_EMAIL,
			'invited@polls.example.com',
			'Invited Person',
			'invited@polls.example.com',
		);
		$this->assertInstanceOf(Share::class, $share);
		// TYPE_EMAIL gets converted to TYPE_EXTERNAL
		$this->assertSame(Share::TYPE_EXTERNAL, $share->getType());
		$this->assertSame($this->poll->getId(), $share->getPollId());
	}

	public function testAddDuplicatePublicShareCreatesNewShare(): void {
		$first = $this->shareService->add($this->poll->getId(), Share::TYPE_PUBLIC);
		$second = $this->shareService->add($this->poll->getId(), Share::TYPE_PUBLIC);
		$this->assertNotSame($first->getId(), $second->getId());
	}

	public function testAddPublicShareLogsAuditEvent(): void {
		$share = null;
		$events = $this->recordAuditEvents(function () use (&$share): void {
			$share = $this->shareService->add($this->poll->getId(), Share::TYPE_PUBLIC);
		});

		$this->assertAuditEvent($events, 'polls.share.created', 'Share %s of type %s for %s was created in poll %s by %s', [
			'shareId' => $share->getId(),
			'shareType' => Share::TYPE_PUBLIC,
			'userId' => '[public]',
			'pollId' => $this->poll->getId(),
			'actor' => 'admin',
		]);
	}

	public function testAddDispatchesCreateEventOnlyForNewOrRestoredShares(): void {
		$add = fn () => $this->shareService->add($this->poll->getId(), Share::TYPE_USER, 'admin');

		$this->requireUniqueShareIndex();

		// admin already has a share, nothing changes
		$this->assertCount(0, $this->recordEvents(ShareCreateEvent::class, $add));

		// adding a deleted share again grants access again
		$this->userShare->setDeleted(time());
		$this->shareMapper->update($this->userShare);
		$this->assertCount(1, $this->recordEvents(ShareCreateEvent::class, $add));
	}

	public function testOpeningPublicShareDispatchesAutoCreateEventOnce(): void {
		$publicShare = $this->addForeignPublicShare();
		$personalShare = null;
		$open = function () use ($publicShare, &$personalShare): void {
			$personalShare = $this->shareService->getEffectiveShare($publicShare->getToken());
		};

		$events = $this->recordEvents(ShareAutoCreateEvent::class, $open);
		$this->assertCount(1, $events);
		$this->assertSame('admin', $events[0]->getActor());
		$this->assertSame(Share::TYPE_USER, $personalShare->getType());

		// the user is already involved now
		$this->assertCount(0, $this->recordEvents(ShareAutoCreateEvent::class, $open));
	}

	public function testOpeningPublicShareLogsAuditEvent(): void {
		$publicShare = $this->addForeignPublicShare();
		$share = null;
		$events = $this->recordAuditEvents(function () use ($publicShare, &$share): void {
			$share = $this->shareService->getEffectiveShare($publicShare->getToken());
		});

		$this->assertAccessViaPublicShare($events, $share, $publicShare, 'admin');
	}

	public function testGuestRegistrationLogsAuditEvent(): void {
		$publicShare = $this->addForeignPublicShare();
		Server::get(IUserSession::class)->setUser(null);
		$this->userSession->cleanSession();
		$this->session->set(UserSession::SESSION_KEY_SHARE_TOKEN, $publicShare->getToken());

		$share = null;
		$events = $this->recordAuditEvents(function () use ($publicShare, &$share): void {
			$share = $this->shareService->registerGuest($publicShare->getToken(), 'Registered Guest');
		});

		$this->assertSame(Share::TYPE_EXTERNAL, $share->getType());
		$this->assertAccessViaPublicShare($events, $share, $publicShare, '[share] ' . $share->getUserId());
	}

	private function assertAccessViaPublicShare(array $events, Share $share, Share $publicShare, string $actor): void {
		$this->assertAuditEvent($events, 'polls.share.created', 'Share %s of type %s for %s was created in poll %s via public share %s by %s', [
			'shareId' => $share->getId(),
			'shareType' => $share->getType(),
			'userId' => $share->getUserId(),
			'pollId' => $publicShare->getPollId(),
			'publicShareId' => $publicShare->getId(),
			'actor' => $actor,
		]);
	}

	/**
	 * Public share of a poll, the current user has no access to
	 */
	private function addForeignPublicShare(): Share {
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('someone_else');
		$this->foreignPoll = $this->pollMapper->insert($poll);

		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($this->foreignPoll->getId());
		$share->setType(Share::TYPE_PUBLIC);
		return $this->shareMapper->insert($share);
	}

	/**
	 * Existing shares are detected by the unique index, which may be missing in the test instance
	 */
	private function requireUniqueShareIndex(): void {
		$duplicate = $this->fm->instance('OCA\Polls\Db\Share');
		$duplicate->setPollId($this->poll->getId());
		$duplicate->setUserId('admin');
		try {
			$duplicate = $this->shareMapper->insert($duplicate);
		} catch (Exception) {
			return;
		}
		$this->shareMapper->delete($duplicate);
		$this->markTestSkipped('Unique index for shares is missing, run occ polls:index:create');
	}

	// --- get ---

	public function testGetShareByToken(): void {
		$share = $this->shareService->get($this->userShare->getToken());
		$this->assertInstanceOf(Share::class, $share);
		$this->assertSame($this->userShare->getId(), $share->getId());
	}

	// --- list ---

	public function testListReturnsPollShares(): void {
		$shares = $this->shareService->list($this->poll->getId());
		$this->assertNotEmpty($shares);
		foreach ($shares as $share) {
			$this->assertSame($this->poll->getId(), $share->getPollId());
		}
	}

	// --- delete / restore ---

	public function testDeleteByTokenSetsDeletedTimestamp(): void {
		$deleted = $this->shareService->deleteByToken($this->userShare->getToken());
		$this->assertGreaterThan(0, $deleted->getDeleted());
	}

	public function testDeleteByTokenLogsAuditEvent(): void {
		$events = $this->recordAuditEvents(fn () => $this->shareService->deleteByToken($this->userShare->getToken()));

		$this->assertAuditEvent($events, 'polls.share.deleted', 'Share %s of type %s for %s in poll %s was deleted by %s', [
			'shareId' => $this->userShare->getId(),
			'shareType' => Share::TYPE_USER,
			'userId' => 'admin',
			'pollId' => $this->poll->getId(),
			'actor' => 'admin',
		]);
	}

	public function testDeletedAdminShareIsLoggedAsAdmin(): void {
		$this->shareService->setType($this->userShare->getToken(), Share::TYPE_ADMIN);
		$events = $this->recordAuditEvents(fn () => $this->shareService->deleteByToken($this->userShare->getToken()));

		$this->assertCount(1, $events);
		$this->assertSame(Share::TYPE_ADMIN, $events[0]->getParameters()['shareType']);
	}

	public function testRestoreByTokenLogsAuditEvent(): void {
		$this->shareService->deleteByToken($this->userShare->getToken());
		$events = $this->recordAuditEvents(fn () => $this->shareService->deleteByToken($this->userShare->getToken(), restore: true));

		$this->assertAuditEvent($events, 'polls.share.restored', 'Share %s of type %s for %s in poll %s was restored by %s', [
			'shareId' => $this->userShare->getId(),
			'shareType' => Share::TYPE_USER,
			'userId' => 'admin',
			'pollId' => $this->poll->getId(),
			'actor' => 'admin',
		]);
	}

	public function testRestoreByTokenClearsDeletedTimestamp(): void {
		$this->shareService->deleteByToken($this->userShare->getToken());
		$restored = $this->shareService->deleteByToken($this->userShare->getToken(), restore: true);
		$this->assertSame(0, $restored->getDeleted());
	}

	// --- lock / unlock ---

	public function testLockByTokenSetsLockedTimestamp(): void {
		$locked = $this->shareService->lockByToken($this->userShare->getToken());
		$this->assertGreaterThan(0, $locked->getLocked());
	}

	public function testLockByTokenLogsAuditEvent(): void {
		$events = $this->recordAuditEvents(fn () => $this->shareService->lockByToken($this->userShare->getToken()));

		$this->assertAuditEvent($events, 'polls.share.locked', 'Share %s of type %s for %s in poll %s was locked by %s', [
			'shareId' => $this->userShare->getId(),
			'shareType' => Share::TYPE_USER,
			'userId' => 'admin',
			'pollId' => $this->poll->getId(),
			'actor' => 'admin',
		]);
	}

	public function testUnlockByTokenLogsAuditEvent(): void {
		$this->shareService->lockByToken($this->userShare->getToken());
		$events = $this->recordAuditEvents(fn () => $this->shareService->lockByToken($this->userShare->getToken(), unlock: true));

		$this->assertAuditEvent($events, 'polls.share.unlocked', 'Share %s of type %s for %s in poll %s was unlocked by %s', [
			'shareId' => $this->userShare->getId(),
			'shareType' => Share::TYPE_USER,
			'userId' => 'admin',
			'pollId' => $this->poll->getId(),
			'actor' => 'admin',
		]);
	}

	public function testUnlockByTokenClearsLockedTimestamp(): void {
		$this->shareService->lockByToken($this->userShare->getToken());
		$unlocked = $this->shareService->lockByToken($this->userShare->getToken(), unlock: true);
		$this->assertSame(0, $unlocked->getLocked());
	}

	public function testLockingWithdrawsAdminRightsPermanently(): void {
		$token = $this->userShare->getToken();
		$this->shareService->setType($token, Share::TYPE_ADMIN);

		$events = $this->recordEvents(ShareTypeChangedEvent::class, fn () => $this->shareService->lockByToken($token));
		$this->assertCount(1, $events);

		$this->shareService->lockByToken($token, unlock: true);
		$this->assertSame(Share::TYPE_USER, $this->shareMapper->findByToken($token)->getStoredType());
	}

	public function testUnlockingWithdrawsAdminRightsOfFormerlyLockedShares(): void {
		$this->userShare->setType(Share::TYPE_ADMIN);
		$this->userShare->setLocked(time());
		$this->shareMapper->update($this->userShare);

		$this->shareService->lockByToken($this->userShare->getToken(), unlock: true);
		$this->assertSame(Share::TYPE_USER, $this->shareMapper->findByToken($this->userShare->getToken())->getStoredType());
	}

	public function testLockedShareCanNotBecomeAdmin(): void {
		$token = $this->userShare->getToken();
		$this->shareService->lockByToken($token);
		$this->shareService->setType($token, Share::TYPE_ADMIN);
		$this->assertSame(Share::TYPE_USER, $this->shareMapper->findByToken($token)->getStoredType());
	}

	public function testRestoringKeepsAdminRights(): void {
		$token = $this->userShare->getToken();
		$this->shareService->setType($token, Share::TYPE_ADMIN);
		$this->shareService->deleteByToken($token);
		$this->shareService->deleteByToken($token, restore: true);
		$this->assertSame(Share::TYPE_ADMIN, $this->shareMapper->findByToken($token)->getType());
	}

	public function testAddingDeletedAdminShareAgainCreatesUserShare(): void {
		$this->requireUniqueShareIndex();
		$token = $this->userShare->getToken();
		$this->shareService->setType($token, Share::TYPE_ADMIN);
		$this->shareService->deleteByToken($token);

		$share = $this->shareService->add($this->poll->getId(), Share::TYPE_USER, 'admin');
		$this->assertSame($this->userShare->getId(), $share->getId());
		$this->assertSame(Share::TYPE_USER, $this->shareMapper->findByToken($share->getToken())->getStoredType());
	}

	// --- setType ---

	public function testSetTypeChangesUserShareToAdmin(): void {
		$updated = $this->shareService->setType($this->userShare->getToken(), Share::TYPE_ADMIN);
		$this->assertSame(Share::TYPE_ADMIN, $updated->getType());
	}

	public function testSetTypeLogsAuditEvent(): void {
		$events = $this->recordAuditEvents(fn () => $this->shareService->setType($this->userShare->getToken(), Share::TYPE_ADMIN));

		$this->assertAuditEvent($events, 'polls.share.role_changed', 'Share %s of user %s in poll %s was changed to type %s by %s', [
			'shareId' => $this->userShare->getId(),
			'userId' => 'admin',
			'pollId' => $this->poll->getId(),
			'type' => Share::TYPE_ADMIN,
			'actor' => 'admin',
		]);
	}

	public function testSetTypeChangesAdminShareToUser(): void {
		// Promote to admin first, then demote back
		$this->shareService->setType($this->userShare->getToken(), Share::TYPE_ADMIN);
		$updated = $this->shareService->setType($this->userShare->getToken(), Share::TYPE_USER);
		$this->assertSame(Share::TYPE_USER, $updated->getType());
	}

	public function testSetTypeRejectsInvalidTransition(): void {
		// Only user↔admin transitions are supported; public→admin must not change
		$publicShare = $this->shareService->add($this->poll->getId(), Share::TYPE_PUBLIC);
		$result = $this->shareService->setType($publicShare->getToken(), Share::TYPE_ADMIN);
		// setType silently returns the unchanged share when transition is not allowed
		$this->assertSame(Share::TYPE_PUBLIC, $result->getType());
	}

	// --- setEmailAddress ---

	public function testSetEmailAddressThrowsForNonExternalShare(): void {
		$this->expectException(InvalidShareTypeException::class);
		$this->shareService->setEmailAddress($this->userShare, 'new@example.com');
	}
}
