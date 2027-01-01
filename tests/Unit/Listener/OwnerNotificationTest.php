<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Listener;

use OCA\Polls\AuditLog\AuditManager;
use OCA\Polls\Cron\OwnerMailJob;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Event\PollArchivedEvent;
use OCA\Polls\Event\PollDeletedEvent;
use OCA\Polls\Event\PollEvent;
use OCA\Polls\Event\PollOwnerChangeEvent;
use OCA\Polls\Event\PollRestoredEvent;
use OCA\Polls\Listener\PollListener;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Notification\Notifier;
use OCA\Polls\Service\ActivityService;
use OCA\Polls\Service\LogService;
use OCA\Polls\Service\MailService;
use OCA\Polls\Service\NotificationService;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\WatchService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;

/**
 * Owners get informed, if somebody else deletes, archives, restores or transfers their polls
 */
class OwnerNotificationTest extends UnitTestCase {
	private const OWNER = 'polls-test-owner';
	private const OTHER = 'polls-test-other';
	private const TITLE = 'Summer party';

	/** @var array<string, IUser> */
	private array $users = [];
	private PollMapper $pollMapper;
	private Poll $poll;
	/** @var list<array> */
	private array $notifications = [];
	/** @var list<array> */
	private array $mailJobs = [];

	protected function setUp(): void {
		parent::setUp();
		foreach ([self::OWNER, self::OTHER] as $userId) {
			$user = Server::get(IUserManager::class)->createUser($userId, 'Test-17d36fdc0e');
			$user->setSystemEMailAddress($userId . '@polls.example.com');
			$this->users[$userId] = $user;
		}

		$this->pollMapper = Server::get(PollMapper::class);
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner(self::OWNER);
		$poll->setTitle(self::TITLE);
		$this->poll = $this->pollMapper->insert($poll);
		$this->actAs('admin');
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		$this->pollMapper->delete($this->poll);
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	private function actAs(string $userId): void {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($userId));
	}

	private function handle(PollEvent $event): void {
		$notificationService = $this->createMock(NotificationService::class);
		$notificationService->method('createNotification')->willReturnCallback(function (array $notification): void {
			$this->notifications[] = $notification;
		});
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(function (string $job, mixed $argument): void {
			if ($job === OwnerMailJob::class) {
				$this->mailJobs[] = $argument;
			}
		});

		(new PollListener(
			$this->createMock(ActivityService::class),
			$this->createMock(AppSettings::class),
			$this->createMock(AuditManager::class),
			$jobList,
			$this->createMock(LogService::class),
			$notificationService,
			$this->createMock(WatchService::class),
			$this->createMock(PollService::class),
		))->handle($event);
	}

	private function changeOwner(string $newOwner): void {
		$oldOwner = $this->poll->getOwner();
		$this->poll->setOwner($newOwner);
		$this->poll = $this->pollMapper->update($this->poll);
		$this->handle(new PollOwnerChangeEvent($this->poll, $oldOwner, $newOwner));
	}

	/**
	 * @return array<string, string> Recipients by message id
	 */
	private static function summary(array $notifications): array {
		return array_column($notifications, 'recipient', 'msgId');
	}

	/**
	 * Mails have to work with the arguments as they are stored in the job list
	 *
	 * @return list<array{to: string, subject: string, text: string, html: string}>
	 */
	private function runMailJobs(): array {
		$mails = [];
		$original = Server::get(IMailer::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createEMailTemplate')->willReturnCallback($original->createEMailTemplate(...));
		$mailer->method('send')->willReturn([]);
		$mailer->method('createMessage')->willReturnCallback(function () use (&$mails): IMessage {
			$message = $this->createMock(IMessage::class);
			$recipient = '';
			$message->method('setTo')->willReturnCallback(function (array $recipients) use ($message, &$recipient): IMessage {
				$recipient = (string)array_key_first($recipients);
				return $message;
			});
			$message->method('useTemplate')->willReturnCallback(function (IEMailTemplate $template) use ($message, &$recipient, &$mails): IMessage {
				$mails[] = [
					'to' => $recipient,
					'subject' => $template->renderSubject(),
					'text' => $template->renderText(),
					'html' => $template->renderHtml(),
				];
				return $message;
			});
			return $message;
		});

		\OC::$server->registerService(IMailer::class, fn () => $mailer);
		try {
			foreach ($this->mailJobs as $job) {
				Server::get(MailService::class)->sendOwnerMail(json_decode(json_encode($job), true));
			}
		} finally {
			\OC::$server->registerService(IMailer::class, fn () => $original);
		}
		return $mails;
	}

	public function testDeletedPoll(): void {
		$this->handle(new PollDeletedEvent($this->poll));

		$this->assertSame([Notifier::NOTIFY_POLL_DELETED_BY_OTHER => self::OWNER], self::summary($this->notifications));

		$mails = $this->runMailJobs();
		$this->assertCount(1, $mails);
		$this->assertSame(self::OWNER . '@polls.example.com', $mails[0]['to']);
		$this->assertStringContainsString('deleted your poll', $mails[0]['subject']);
		$this->assertStringContainsString('deleted your poll "' . self::TITLE . '"', $mails[0]['text']);
	}

	public function testTransferredPoll(): void {
		$this->changeOwner(self::OTHER);

		$this->assertSame([
			Notifier::NOTIFY_POLL_CHANGED_OWNER => self::OWNER,
			Notifier::NOTIFY_POLL_RECEIVED => self::OTHER,
		], self::summary($this->notifications));

		$mails = $this->runMailJobs();
		$this->assertCount(1, $mails);
		$this->assertSame(self::OWNER . '@polls.example.com', $mails[0]['to']);
		$this->assertStringContainsString(self::OTHER . ' is the new owner', $mails[0]['subject']);
		$this->assertStringContainsString('transferred your poll "' . self::TITLE . '" to ' . self::OTHER, $mails[0]['text']);
	}

	public function testTakenOverPoll(): void {
		$this->changeOwner('admin');

		$this->assertSame([Notifier::NOTIFY_POLL_TAKEOVER => self::OWNER], self::summary($this->notifications));

		$mails = $this->runMailJobs();
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('took over your poll "' . self::TITLE . '"', $mails[0]['text']);
	}

	public function testArchivedAndRestoredPollSendsNoMail(): void {
		$this->handle(new PollArchivedEvent($this->poll));
		$this->handle(new PollRestoredEvent($this->poll));

		$this->assertSame([
			Notifier::NOTIFY_POLL_ARCHIVED_BY_OTHER => self::OWNER,
			Notifier::NOTIFY_POLL_RESTORED_BY_OTHER => self::OWNER,
		], self::summary($this->notifications));
		$this->assertSame([], $this->mailJobs);
	}

	public function testOwnActionsAreNotNotified(): void {
		$this->actAs(self::OWNER);
		$this->handle(new PollArchivedEvent($this->poll));
		$this->handle(new PollRestoredEvent($this->poll));
		$this->handle(new PollDeletedEvent($this->poll));
		$this->assertSame([], $this->notifications);

		$this->changeOwner(self::OTHER);
		$this->assertSame([Notifier::NOTIFY_POLL_RECEIVED => self::OTHER], self::summary($this->notifications));
		$this->assertSame([], $this->mailJobs);
	}

	public function testTitleIsEscapedInMail(): void {
		$this->poll->setTitle('<b>Summer</b> & party');
		$this->poll = $this->pollMapper->update($this->poll);
		$this->handle(new PollDeletedEvent($this->poll));

		$this->assertStringNotContainsString('<b>Summer</b>', $this->runMailJobs()[0]['html']);
	}

	public function testDeletedAccountGetsNoMail(): void {
		$this->handle(new PollDeletedEvent($this->poll));
		$this->mailJobs[0]['recipient'] = 'polls-test-unknown';
		$this->assertSame([], $this->runMailJobs());
	}
}
