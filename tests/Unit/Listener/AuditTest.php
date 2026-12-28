<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Listener;

use OCA\Polls\AuditLog\AuditManager;
use OCA\Polls\AuditLog\Operation;
use OCA\Polls\Db\Share;
use OCA\Polls\Event\AppSettingsUpdatedEvent;
use OCA\Polls\Event\PollOwnerChangeEvent;
use OCA\Polls\Event\ShareAutoCreateEvent;
use OCA\Polls\Event\ShareLockedEvent;
use OCA\Polls\Event\ShareRegistrationEvent;
use OCA\Polls\Event\ShareTypeChangedEvent;
use OCA\Polls\Event\VotesDeletedEvent;
use OCA\Polls\Listener\BaseListener;
use OCA\Polls\Listener\PollListener;
use OCA\Polls\Listener\ShareListener;
use OCA\Polls\Listener\VoteListener;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\ActivityService;
use OCA\Polls\Service\LogService;
use OCA\Polls\Service\NotificationService;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\WatchService;
use OCA\Polls\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The other audited events are covered by the tests of the services
 */
class AuditTest extends TestCase {
	use RecordsAuditEvents;

	private AuditManager&MockObject $auditManager;
	private LogService&MockObject $logService;

	protected function setUp(): void {
		parent::setUp();
		$this->auditManager = $this->createMock(AuditManager::class);
		$this->logService = $this->createMock(LogService::class);
	}

	public function testAppSettingsUpdateIsLogged(): void {
		$events = $this->recordAuditEvents(
			fn () => Server::get(IEventDispatcher::class)->dispatchTyped(new AppSettingsUpdatedEvent(['allowCombo', 'disclaimer']))
		);

		$this->assertCount(1, $events);
		$this->assertSame('allowCombo, disclaimer', $events[0]->getParameters()['changedKeys']);
	}

	public function testRemovedGroupIsNamedInAppSettingsEntry(): void {
		$events = $this->recordAuditEvents(
			fn () => Server::get(IEventDispatcher::class)->dispatchTyped(new AppSettingsUpdatedEvent(['comboGroups'], 'deleted'))
		);

		$this->assertCount(1, $events);
		$this->assertSame('deleted', $events[0]->getParameters()['group']);
		$this->assertSame('comboGroups', $events[0]->getParameters()['changedKeys']);
	}

	public function testRepeatedOwnerChangeIsLogged(): void {
		$violation = $this->createMock(Exception::class);
		$violation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->logService->expects($this->once())->method('setLog')->willThrowException($violation);
		$event = $this->createMock(PollOwnerChangeEvent::class);
		$event->method('getLogId')->willReturn(PollOwnerChangeEvent::OWNER_CHANGE);

		$this->auditManager->expects($this->once())->method('log')->with(Operation::PollOwnerChanged);
		$this->createListener(PollListener::class)->handle($event);
	}

	public function testVotesDeletedByUnknownActorAreLogged(): void {
		$this->auditManager->expects($this->once())->method('log')->with(Operation::VotesDeleted);
		$this->createListener(VoteListener::class)->handle($this->votesDeletedEvent(''));
	}

	public function testOwnVotesDeletedAreNotLogged(): void {
		$this->auditManager->expects($this->never())->method('log');
		$this->createListener(VoteListener::class)->handle($this->votesDeletedEvent('bob'));
	}

	public function testVotesDeletedFromLockedAnonymousPollAreNotLogged(): void {
		$event = $this->votesDeletedEvent('admin');
		$event->method('isPollRealAnonymous')->willReturn(true);
		$this->auditManager->expects($this->never())->method('log');
		$this->createListener(VoteListener::class)->handle($event);
	}

	public function testRegistrationToLockedAnonymousPollIsNotLogged(): void {
		$this->auditManager->expects($this->never())->method('log');
		foreach ([ShareAutoCreateEvent::class, ShareRegistrationEvent::class] as $class) {
			$event = $this->createMock($class);
			$event->method('isPollRealAnonymous')->willReturn(true);
			$this->createListener(ShareListener::class)->handle($event);
		}
	}

	public function testStoredTypeOfLockedAdminShareIsLogged(): void {
		$share = $this->createMock(Share::class);
		$share->method('getType')->willReturn(Share::TYPE_USER);
		$share->method('getStoredType')->willReturn(Share::TYPE_ADMIN);
		$types = [];
		$this->auditManager->method('log')->willReturnCallback(
			function (Operation $operation, string $message, array $parameters) use (&$types): void {
				$types[] = $parameters['shareType'] ?? $parameters['type'];
			}
		);

		foreach ([ShareLockedEvent::class, ShareTypeChangedEvent::class] as $class) {
			$event = $this->createMock($class);
			$event->method('getShare')->willReturn($share);
			$this->createListener(ShareListener::class)->handle($event);
		}
		$this->assertSame([Share::TYPE_ADMIN, Share::TYPE_ADMIN], $types);
	}

	private function votesDeletedEvent(string $actorId): VotesDeletedEvent&MockObject {
		$event = $this->createMock(VotesDeletedEvent::class);
		$event->method('getActor')->willReturn($actorId);
		$event->method('getParticipantId')->willReturn('bob');
		return $event;
	}

	/**
	 * @param class-string<BaseListener> $class
	 */
	private function createListener(string $class): BaseListener {
		return new $class(
			$this->createMock(ActivityService::class),
			$this->createMock(AppSettings::class),
			$this->auditManager,
			$this->createMock(IJobList::class),
			$this->logService,
			$this->createMock(NotificationService::class),
			$this->createMock(WatchService::class),
			$this->createMock(PollService::class),
		);
	}
}
