<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Cron;

use OCA\Polls\Cron\JanitorCron;
use OCA\Polls\Cron\UserDeletedJob;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Event\PollAutoDeletedEvent;
use OCA\Polls\Listener\PollListener;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\ActivityService;
use OCA\Polls\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as ActivityManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use ReflectionMethod;
use ReflectionProperty;

class AutoDeletedPollsTest extends UnitTestCase {
	use RecordsAuditEvents;

	private const MESSAGE = 'Poll %s of user %s was deleted by %s via background job (%s)';
	// Only affects polls archived before the year 2000, so real polls of the test instance are safe
	private const RETENTION_DAYS = 10000;

	private PollMapper $pollMapper;
	/** @var Poll[] */
	private array $polls = [];

	protected function setUp(): void {
		parent::setUp();
		// background jobs run without a user
		Server::get(IUserSession::class)->setUser(null);
		$this->pollMapper = Server::get(PollMapper::class);
	}

	protected function tearDown(): void {
		parent::tearDown();
		foreach ($this->polls as $poll) {
			$this->pollMapper->delete($poll);
		}
	}

	public function testExpiredArchivedPollsAreLogged(): void {
		$expired = $this->createPoll('retention_owner', 1);
		$archived = $this->createPoll('retention_owner', time());
		$active = $this->createPoll('retention_owner', 0);

		$appSettings = $this->createMock(AppSettings::class);
		$appSettings->method('getAutoDeleteEnabled')->willReturn(true);
		$appSettings->method('getAutoDeleteOffsetDays')->willReturn(self::RETENTION_DAYS);
		$janitorCron = Server::get(JanitorCron::class);
		(new ReflectionProperty($janitorCron, 'appSettings'))->setValue($janitorCron, $appSettings);

		$events = $this->recordAuditEvents(fn () => $this->runJob($janitorCron, null));

		$this->assertCount(1, $events);
		$this->assertAuditEvent($events, 'polls.poll.deleted', self::MESSAGE, [
			'pollId' => $expired->getId(),
			'owner' => 'retention_owner',
			'actor' => '[cron]',
			'reason' => PollAutoDeletedEvent::REASON_RETENTION,
		]);
		$this->assertFalse($this->pollExists($expired));
		$this->assertTrue($this->pollExists($archived));
		$this->assertTrue($this->pollExists($active));
	}

	public function testManuallyStartedJobIsAttributedToAdmin(): void {
		$this->createPoll('deleted_owner', 0);
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));

		$events = $this->recordAuditEvents(
			fn () => $this->runJob(Server::get(UserDeletedJob::class), ['userId' => 'deleted_owner'])
		);

		$this->assertCount(1, $events);
		$this->assertSame('admin', $events[0]->getParameters()['actor']);
	}

	public function testPollsOfDeletedAccountAreLogged(): void {
		$first = $this->createPoll('deleted_owner', 0);
		$second = $this->createPoll('deleted_owner', time());
		$other = $this->createPoll('other_owner', 0);

		$events = $this->recordAuditEvents(
			fn () => $this->runJob(Server::get(UserDeletedJob::class), ['userId' => 'deleted_owner'])
		);

		$this->assertSame(
			[$first->getId(), $second->getId()],
			array_map(static fn ($event) => $event->getParameters()['pollId'], $events)
		);
		$this->assertSame(PollAutoDeletedEvent::REASON_OWNER_DELETED, $events[0]->getParameters()['reason']);
		$this->assertFalse($this->pollExists($first));
		$this->assertFalse($this->pollExists($second));
		$this->assertTrue($this->pollExists($other));
	}

	/**
	 * The owner decides in the activity settings how to be informed
	 */
	public function testOwnerIsInformedAboutExpiredPollsOnly(): void {
		$activities = [];
		$activityManager = $this->createMock(ActivityManager::class);
		$activityManager->method('generateEvent')->willReturnCallback(Server::get(ActivityManager::class)->generateEvent(...));
		$activityManager->method('publish')->willReturnCallback(function (IEvent $event) use (&$activities): void {
			$activities[] = $event;
		});
		$activityService = clone Server::get(ActivityService::class);
		(new ReflectionProperty($activityService, 'activityManager'))->setValue($activityService, $activityManager);
		$listener = clone Server::get(PollListener::class);
		(new ReflectionProperty($listener, 'activityService'))->setValue($listener, $activityService);

		$listener->handle(new PollAutoDeletedEvent(1, 'retention_owner', 'Summer party', PollAutoDeletedEvent::REASON_RETENTION));
		$listener->handle(new PollAutoDeletedEvent(2, 'deleted_owner', 'Other party', PollAutoDeletedEvent::REASON_OWNER_DELETED));

		$this->assertCount(1, $activities);
		$this->assertSame('retention_owner', $activities[0]->getAffectedUser());
		$this->assertSame(PollAutoDeletedEvent::ACTIVITY_TYPE, $activities[0]->getType());
		$this->assertSame('Summer party', $activities[0]->getSubjectParameters()['pollTitle']['name']);
		$this->assertSame(
			'Your archived poll {pollTitle} was deleted automatically',
			$activityService->getActivityMessage($activities[0], 'en'),
		);
	}

	private function createPoll(string $owner, int $deleted): Poll {
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner($owner);
		$poll->setDeleted($deleted);
		return $this->polls[] = $this->pollMapper->insert($poll);
	}

	private function runJob(object $job, ?array $argument): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}

	private function pollExists(Poll $poll): bool {
		try {
			$this->pollMapper->get($poll->getId());
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}
}
