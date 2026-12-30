<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Db\Option;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Model\DateTimeImmutable;
use OCA\Polls\Service\MailService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;

class AutoReminderTest extends UnitTestCase {
	private const DAY = 86400;

	private IMailer $originalMailer;
	private PollMapper $pollMapper;
	private ShareMapper $shareMapper;
	private Poll $poll;
	private Share $share;
	/** @var string[] */
	private array $recipients = [];

	protected function setUp(): void {
		parent::setUp();
		$this->pollMapper = Server::get(PollMapper::class);
		$this->shareMapper = Server::get(ShareMapper::class);

		$this->originalMailer = Server::get(IMailer::class);
		$message = $this->createMock(IMessage::class);
		$message->method('setTo')->willReturnCallback(function (array $recipients) use ($message): IMessage {
			array_push($this->recipients, ...array_keys($recipients));
			return $message;
		});
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('createEMailTemplate')->willReturnCallback($this->originalMailer->createEMailTemplate(...));
		\OC::$server->registerService(IMailer::class, fn () => $mailer);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setType(Poll::TYPE_TEXT);
		$poll->setTimezoneName('');
		$poll->setCreated(time() - 20 * self::DAY);
		$poll->setDeleted(0);
		$poll->setMiscSettings('{"autoReminder":true}');
		$this->poll = $this->pollMapper->insert($poll);

		// The timezone is unknown until the participant opens the poll
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($this->poll->getId());
		$share->setType(Share::TYPE_EMAIL);
		$share->setUserId('polls_reminder_participant');
		$share->setDisplayName('Participant');
		$share->setEmailAddress('reminder@polls.example.com');
		$share->setTimeZoneName('');
		$share->setDeleted(0);
		$share->setReminderSent(0);
		$this->share = $this->shareMapper->insert($share);
	}

	protected function tearDown(): void {
		$this->pollMapper->delete($this->poll);
		$original = $this->originalMailer;
		\OC::$server->registerService(IMailer::class, fn () => $original);
		parent::tearDown();
	}

	/**
	 * @return bool true, if the participant got a mail
	 */
	private function remind(?int $expire = null): bool {
		if ($expire !== null) {
			$this->poll->setExpire($expire);
			$this->pollMapper->update($this->poll);
		}
		$this->recipients = [];
		Server::get(MailService::class)->sendAutoReminder();
		return in_array('reminder@polls.example.com', $this->recipients, true);
	}

	private function getReminderSent(): int {
		return $this->shareMapper->findByToken($this->share->getToken())->getReminderSent();
	}

	private function addOption(int $timestamp, bool $deleted = false): void {
		$option = new Option();
		$option->setPoll($this->poll->getId());
		$option->setDateTime(new DateTimeImmutable($timestamp));
		$option->setDeleted($deleted ? time() : 0);
		Server::get(OptionMapper::class)->insert($option);
	}

	public function testRemindOnlyOnceAndNotTooEarly(): void {
		$this->assertFalse($this->remind(time() + 10 * self::DAY));
		$this->assertSame(0, $this->getReminderSent());

		$this->assertTrue($this->remind(time() + self::DAY));
		$this->assertGreaterThan(0, $this->getReminderSent());

		$this->assertFalse($this->remind());
	}

	public function testMissingEmailAddressDoesNotMarkTooEarly(): void {
		$this->share->setEmailAddress('');
		$this->shareMapper->update($this->share);
		$this->remind(time() + 10 * self::DAY);
		$this->assertSame(0, $this->getReminderSent());
	}

	public function testWronglyMarkedSharesAreReminded(): void {
		$this->share->setReminderSent(time() - 10 * self::DAY);
		$this->shareMapper->update($this->share);
		$this->assertTrue($this->remind(time() + self::DAY));
	}

	public function testClosedPollIsNotReminded(): void {
		$this->assertFalse($this->remind(time() - 60));
	}

	public function testDatePollUsesFirstExistingOption(): void {
		$this->poll->setType(Poll::TYPE_DATE);
		// Must not stop the job
		$this->assertFalse($this->remind(0));

		$this->addOption(time() + self::DAY, true);
		$this->addOption(time() + 10 * self::DAY);
		$this->assertFalse($this->remind());
		$this->assertSame(0, $this->getReminderSent());

		$this->addOption(time() + self::DAY + 60);
		$this->assertTrue($this->remind());
	}
}
