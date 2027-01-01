<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Notification;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Model\User\Console;
use OCA\Polls\Notification\Notifier;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Server;

class NotifierTest extends UnitTestCase {
	private Notifier $notifier;
	private PollMapper $pollMapper;
	private Poll $poll;

	protected function setUp(): void {
		parent::setUp();
		$this->notifier = Server::get(Notifier::class);
		$this->pollMapper = Server::get(PollMapper::class);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setTitle('Notified poll');
		$this->poll = $this->pollMapper->insert($poll);
	}

	protected function tearDown(): void {
		parent::tearDown();
		try {
			$this->pollMapper->delete($this->poll);
		} catch (\Exception) {
			// already deleted by test
		}
	}

	/**
	 * Creates the notification the same way as NotificationService does
	 */
	private function notification(string $subject, array $parameters): INotification {
		return Server::get(IManager::class)->createNotification()
			->setApp(Application::APP_ID)
			->setUser('admin')
			->setDateTime(new \DateTime())
			->setObject('poll', (string)$this->poll->getId())
			->setSubject($subject, $parameters);
	}

	public function testOwnerChangeNotification(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_POLL_CHANGED_OWNER, [
			'actor' => 'admin',
			'newOwner' => 'admin',
			'pollTitle' => 'Notified poll',
		]), 'en');

		$this->assertStringContainsString('is the new owner of your poll', $notification->getParsedSubject());
		$this->assertStringContainsString('Notified poll', $notification->getRichSubject());
	}

	/**
	 * Ownership was transferred by occ
	 */
	public function testOwnerChangeNotificationByOcc(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_POLL_CHANGED_OWNER, [
			'actor' => Console::ID,
			'newOwner' => 'admin',
			'pollTitle' => 'Notified poll',
		]), 'en');

		$this->assertStringContainsString('is the new owner of your poll', $notification->getParsedSubject());
		$this->assertSame('Console User', $notification->getRichSubjectParameters()['actor']['name']);
	}

	public function testNotificationWithUnknownActorIsNotParsed(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_INVITATION, [
			'actor' => 'unknown-user',
		]), 'en');

		$this->assertSame('', $notification->getParsedSubject());
	}

	/**
	 * The owner of the poll must not be named instead
	 */
	public function testInvitationWithoutActor(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_INVITATION, [
			'pollId' => $this->poll->getId(),
			'recipient' => 'admin',
		]), 'en');

		$this->assertSame('Someone invited you to a poll', $notification->getParsedSubject());
	}

	public function testRestoredPollNotification(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_POLL_RESTORED_BY_OTHER, [
			'actor' => 'admin',
			'pollTitle' => 'Notified poll',
		]), 'en');

		$this->assertStringContainsString('restored your poll', $notification->getParsedSubject());
		$this->assertStringContainsString('Notified poll', $notification->getRichSubject());
	}

	public function testReceivedPollNotification(): void {
		$notification = $this->notifier->prepare($this->notification(Notifier::NOTIFY_POLL_RECEIVED, [
			'actor' => 'admin',
			'pollTitle' => 'Notified poll',
		]), 'en');

		$this->assertStringContainsString('made you the owner of a poll', $notification->getParsedSubject());
		$this->assertStringContainsString('Notified poll', $notification->getRichSubject());
	}

	public function testDeletedPollNotificationWorksWithoutPoll(): void {
		$notification = $this->notification(Notifier::NOTIFY_POLL_DELETED_BY_OTHER, [
			'actor' => 'admin',
			'pollTitle' => 'Notified poll',
		]);
		$this->pollMapper->delete($this->poll);

		$notification = $this->notifier->prepare($notification, 'en');

		$this->assertStringContainsString('deleted your poll', $notification->getParsedSubject());
		$this->assertStringContainsString('Notified poll', $notification->getRichSubject());
		$this->assertSame('', $notification->getLink());
	}
}
