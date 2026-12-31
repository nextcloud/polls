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
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Exceptions\InvalidEmailAddress;
use OCA\Polls\Exceptions\InvalidShareTypeException;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\ISession;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;

/**
 * Mails with the personal link for external participants
 */
class PersonalLinkMailTest extends UnitTestCase {
	private const ADDRESS = 'participant@polls.example.com';
	private const OTHER_ADDRESS = 'other@polls.example.com';

	private IMailer $originalMailer;
	private PollMapper $pollMapper;
	private ShareMapper $shareMapper;
	private ShareService $shareService;
	private Poll $poll;
	private bool $isMailServerDown = false;
	/** @var list<array{to: string, subject: string, text: string}> */
	private array $mails = [];

	protected function setUp(): void {
		parent::setUp();
		$this->pollMapper = Server::get(PollMapper::class);
		$this->shareMapper = Server::get(ShareMapper::class);
		$this->shareService = Server::get(ShareService::class);

		$this->originalMailer = Server::get(IMailer::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturnCallback($this->createMessage(...));
		$mailer->method('send')->willReturnCallback(fn (): array => $this->isMailServerDown
			? throw new \RuntimeException('Mail server is down')
			: []);
		$mailer->method('createEMailTemplate')->willReturnCallback($this->originalMailer->createEMailTemplate(...));
		\OC::$server->registerService(IMailer::class, fn () => $mailer);

		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setTitle('Summer party');
		$poll->setDeleted(0);
		$this->poll = $this->pollMapper->insert($poll);
	}

	protected function tearDown(): void {
		$this->pollMapper->delete($this->poll);
		$original = $this->originalMailer;
		\OC::$server->registerService(IMailer::class, fn () => $original);
		parent::tearDown();
	}

	private function createMessage(): IMessage {
		$recipient = '';
		$message = $this->createMock(IMessage::class);
		$message->method('setTo')->willReturnCallback(function (array $recipients) use ($message, &$recipient): IMessage {
			$recipient = (string)array_key_first($recipients);
			return $message;
		});
		$message->method('useTemplate')->willReturnCallback(function (IEMailTemplate $template) use ($message, &$recipient): IMessage {
			$this->mails[] = [
				'to' => $recipient,
				'subject' => $template->renderSubject(),
				'text' => $template->renderText(),
			];
			return $message;
		});
		return $message;
	}

	/**
	 * Register an external participant via a public link
	 */
	private function register(string $publicPollEmail, string $emailAddress = ''): Share {
		$publicShare = $this->fm->instance('OCA\Polls\Db\Share');
		$publicShare->setPollId($this->poll->getId());
		$publicShare->setType(Share::TYPE_PUBLIC);
		$publicShare->setMiscSettings('');
		$publicShare->setPublicPollEmail($publicPollEmail);
		$publicShare->setDeleted(0);
		$publicShare = $this->shareMapper->insert($publicShare);

		Server::get(IUserSession::class)->setUser(null);
		Server::get(UserSession::class)->cleanSession();
		Server::get(ISession::class)->set(UserSession::SESSION_KEY_SHARE_TOKEN, $publicShare->getToken());

		$share = $this->shareService->registerGuest($publicShare->getToken(), 'Participant', $emailAddress);
		return $this->shareMapper->findByToken($share->getToken());
	}

	private function getStoredAddress(Share $share): string {
		return $this->shareMapper->findByToken($share->getToken())->getEmailAddress();
	}

	public function testRegistrationConfirmsParticipation(): void {
		$share = $this->register(Share::EMAIL_OPTIONAL, self::ADDRESS);

		$this->assertCount(1, $this->mails);
		$this->assertSame(self::ADDRESS, $this->mails[0]['to']);
		$this->assertSame('Your participation in the poll "Summer party"', $this->mails[0]['subject']);
		$this->assertStringContainsString($share->getURL(), $this->mails[0]['text']);
		$this->assertStringNotContainsString('invited', $this->mails[0]['text']);
		$this->assertGreaterThan(0, $share->getInvitationSent());
	}

	public function testRegistrationWithoutAddressSendsNoMail(): void {
		$this->register(Share::EMAIL_OPTIONAL);
		$this->assertSame([], $this->mails);
	}

	public function testRegistrationIgnoresAddressIfDisabled(): void {
		$share = $this->register(Share::EMAIL_DISABLED, self::ADDRESS);

		$this->assertSame([], $this->mails);
		$this->assertSame('', $share->getEmailAddress());
	}

	public function testPersonalLinkIsSentToStoredAddress(): void {
		$share = $this->register(Share::EMAIL_OPTIONAL, self::ADDRESS);
		$this->mails = [];

		$result = $this->shareService->sendPersonalLink($share)->jsonSerialize();

		$this->assertSame(1, $result['countSentMails']);
		$this->assertCount(1, $this->mails);
		$this->assertSame(self::ADDRESS, $this->mails[0]['to']);
		$this->assertSame('Your personal link to the poll "Summer party"', $this->mails[0]['subject']);
		$this->assertStringContainsString($share->getURL(), $this->mails[0]['text']);
		$this->assertStringNotContainsString('invited', $this->mails[0]['text']);
	}

	public function testNewAddressIsStored(): void {
		$share = $this->register(Share::EMAIL_OPTIONAL, self::ADDRESS);
		$this->mails = [];

		$this->shareService->sendPersonalLink($share, self::OTHER_ADDRESS);

		$this->assertSame([self::OTHER_ADDRESS], array_column($this->mails, 'to'));
		$this->assertSame(self::OTHER_ADDRESS, $this->getStoredAddress($share));
		// The answer of the request contains the new address
		$this->assertSame(self::OTHER_ADDRESS, $share->jsonSerialize()['user']['emailAddress']);
	}

	public function testAddressIsNotStoredIfDisabled(): void {
		$share = $this->register(Share::EMAIL_DISABLED);

		$result = $this->shareService->sendPersonalLink($share, self::ADDRESS)->jsonSerialize();

		$this->assertSame(self::ADDRESS, $result['sentMails'][0]['emailAddress']);
		$this->assertSame([self::ADDRESS], array_column($this->mails, 'to'));
		$this->assertStringContainsString($share->getURL(), $this->mails[0]['text']);
		$this->assertSame('', $this->getStoredAddress($share));

		// Without an address the link cannot be sent again
		$result = $this->shareService->sendPersonalLink($share)->jsonSerialize();
		$this->assertSame(1, $result['countAbortedMails']);
		$this->assertCount(1, $this->mails);
	}

	public function testInvalidAddressIsRejected(): void {
		$share = $this->register(Share::EMAIL_OPTIONAL, self::ADDRESS);
		$this->mails = [];

		try {
			$this->shareService->sendPersonalLink($share, 'not an address');
			$this->fail('The address was accepted');
		} catch (InvalidEmailAddress) {
			$this->assertSame([], $this->mails);
			$this->assertSame(self::ADDRESS, $this->getStoredAddress($share));
		}
	}

	private function addShare(string $type, string $userId, string $emailAddress = ''): Share {
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($this->poll->getId());
		$share->setType($type);
		$share->setUserId($userId);
		$share->setDisplayName($userId);
		$share->setEmailAddress($emailAddress);
		$share->setInvitationSent(0);
		$share->setDeleted(0);
		return $this->shareMapper->insert($share);
	}

	private function vote(Share $share): void {
		$vote = $this->fm->instance('OCA\Polls\Db\Vote');
		$vote->setPollId($this->poll->getId());
		$vote->setUserId($share->getUserId());
		Server::get(VoteMapper::class)->insert($vote);
	}

	/**
	 * Invite everyone as owner of the poll
	 *
	 * @return string[] addresses, a mail was sent to
	 */
	private function inviteAll(): array {
		Server::get(UserSession::class)->cleanSession();
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));
		$this->shareService->sendAllInvitations($this->poll->getId());
		return array_column($this->mails, 'to');
	}

	public function testInviteAllSkipsVoters(): void {
		$this->addShare(Share::TYPE_EXTERNAL, 'unaware', self::ADDRESS);
		$this->vote($this->addShare(Share::TYPE_EXTERNAL, 'voter', self::OTHER_ADDRESS));

		$this->assertSame([self::ADDRESS], $this->inviteAll());
	}

	private function invite(string $type, string $userId, string $emailAddress = ''): Share {
		$share = $this->addShare($type, $userId, $emailAddress);
		$this->shareService->sendInvitation($share);
		return $this->shareMapper->findByToken($share->getToken());
	}

	public function testInvitedAfterMailWasSent(): void {
		$this->assertGreaterThan(0, $this->invite(Share::TYPE_EXTERNAL, 'invited', self::ADDRESS)->getInvitationSent());
	}

	public function testNotInvitedWithoutAddress(): void {
		$this->assertSame(0, $this->invite(Share::TYPE_EXTERNAL, 'no-address')->getInvitationSent());
	}

	public function testNotInvitedIfMailFails(): void {
		$this->isMailServerDown = true;
		$this->assertSame(0, $this->invite(Share::TYPE_EXTERNAL, 'mail-fails', self::ADDRESS)->getInvitationSent());
	}

	public function testAccountIsInvitedByNotification(): void {
		$this->isMailServerDown = true;
		$this->assertGreaterThan(0, $this->invite(Share::TYPE_USER, 'admin')->getInvitationSent());
	}

	public function testPublicLinkIsNotSent(): void {
		$share = $this->fm->instance('OCA\Polls\Db\Share');
		$share->setPollId($this->poll->getId());
		$share->setType(Share::TYPE_PUBLIC);

		$this->expectException(InvalidShareTypeException::class);
		$this->shareService->sendPersonalLink($share, self::ADDRESS);
	}
}
