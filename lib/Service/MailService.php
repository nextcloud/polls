<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Service;

use OCA\Polls\Db\Log;
use OCA\Polls\Db\LogMapper;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\SubscriptionMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Exceptions\InvalidEmailAddress;
use OCA\Polls\Exceptions\NoDeadLineException;
use OCA\Polls\Exceptions\NoEmailAddress;
use OCA\Polls\Helper\Anonymity;
use OCA\Polls\Model\Mail\ConfirmationMail;
use OCA\Polls\Model\Mail\InvitationMail;
use OCA\Polls\Model\Mail\MailBase;
use OCA\Polls\Model\Mail\NotificationMail;
use OCA\Polls\Model\Mail\OwnerMail;
use OCA\Polls\Model\Mail\PersonalLinkMail;
use OCA\Polls\Model\Mail\RegistrationMail;
use OCA\Polls\Model\Mail\ReminderMail;
use OCA\Polls\Model\ReminderDeadline;
use OCA\Polls\Model\SentResult;
use OCA\Polls\Model\UserBase;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;

class MailService {
	/** @var Log[] * */
	private array $logs;

	// regular expression to extract the email address and name
	private const REGEX_PARSE_MAIL_AND_NAME = '/(?:[^<]*<)?([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})(?:>)?$/';

	// Regex for a check, if an email string is contained
	private const REGEX_CONTAINS_EMAIL_ADDRESS = '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/';

	// Regex for extracting only email address
	//  private const REGEX_PARSE_MAIL = '/^([^<>@\s]+@[^\s<>]+\.[a-zA-Z]{2,})$/';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private LoggerInterface $logger,
		private LogMapper $logMapper,
		private OptionMapper $optionMapper,
		private PollMapper $pollMapper,
		private ShareMapper $shareMapper,
		private SubscriptionMapper $subscriptionMapper,
		private UserMapper $userMapper,
	) {
		$this->logs = [];
	}

	/**
	 * Validate string as email address
	 *
	 * @return bool
	 */
	private static function isValidEmail(string $eMailAddress): bool {
		# Rely on PHP's filter
		return (bool)filter_var($eMailAddress, FILTER_VALIDATE_EMAIL);
		// Alternative
		// return (bool) preg_match(self::REGEX_VALID_MAIL, $eMailAddress);
	}

	/**
	 * Validate email address and throw an exception
	 * return true, if email address is a valid
	 *
	 * @return true
	 */
	public static function validateEmailAddress(string $eMailAddress, bool $emptyIsValid = false): bool {
		if ((!$eMailAddress && $emptyIsValid) || self::isValidEmail($eMailAddress)) {
			return true;
		}

		throw new InvalidEmailAddress;
	}

	/**
	 * Extracts the email address and name from an input string.
	 *
	 * Allows to parse and explode email strings into its email address and name parts
	 * valid inputs:
	 * - Peter User peter.user@foo.com, Peter User \<peter.user@foo.com\>
	 * - peter.user@foo.com, \<peter.user@foo.com\>
	 * - (Info: Please ignore backslashes if visible in front of "<" and ">")
	 *
	 * @param string $eMailString The input string containing an email address and optionally a name.
	 * @return array Associative array with keys 'eMailString', 'email', and 'name'.
	 * @throws InvalidEmailAddress If an invalid email address or inalid email format is found
	 * @throws NoEmailAddress If no email address is found
	 */
	public static function extractEmailAddressAndName($eMailString): array {
		// Trim the input string
		$eMailString = trim($eMailString);

		preg_match(self::REGEX_PARSE_MAIL_AND_NAME, $eMailString, $matches);

		// Check if the found element is a valid email address
		$emailAddress = (isset($matches[1]) && trim($matches[1]) !== '') ? trim($matches[1]) : null;
		if ($emailAddress !== null && filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
			// Extract the name based on the input string
			$displayName = trim(str_replace(['<', '>'], '', str_replace($emailAddress, '', $eMailString)));

			return ['input' => $eMailString, 'emailAddress' => $emailAddress, 'displayName' => $displayName];
		}

		if (preg_match(self::REGEX_CONTAINS_EMAIL_ADDRESS, $eMailString)) {
			throw new InvalidEmailAddress($eMailString);
		}

		throw new NoEmailAddress($eMailString);
	}

	/** @psalm-suppress PossiblyUnusedMethod */
	public static function parseEmailStrings(array $emailArray): array {
		$validEmails = [];
		$invalidEmails = [];
		$noEmails = [];

		foreach ($emailArray as $emailString) {
			try {
				$validEmails[] = self::extractEmailAddressAndName($emailString);
			} catch (NoEmailAddress $invalidEmail) {
				$noEmails[] = $invalidEmail;
			} catch (InvalidEmailAddress $invalidEmail) {
				// Contained an email string, but this email string is an invalid email address
				$invalidEmails[] = $invalidEmail;
			}
		}

		return [
			'validEmails' => $validEmails,
			'invalidEmails' => $invalidEmails,
			'noEmails' => $noEmails,
		];
	}

	public function sendNotifications(): void {
		$polls = [];
		$subscriptions = [];
		$this->logs = $this->logMapper->findUnprocessed();

		$pollIds = array_values(array_unique(array_map(fn ($log) => $log->getPollId(), $this->logs)));

		// collect subscriptions for the polls to notify
		foreach ($pollIds as $pollId) {
			$pollSubscriptions = $this->subscriptionMapper->findAllByPoll($pollId);
			if ($pollSubscriptions === []) {
				continue;
			}
			try {
				$polls[$pollId] = $this->pollMapper->get($pollId);
			} catch (DoesNotExistException) {
				continue;
			}
			$subscriptions = array_merge($subscriptions, $pollSubscriptions);
		}

		foreach ($subscriptions as $subscription) {
			try {
				$poll = $polls[$subscription->getPollId()];
				$subscription->setNotifyLogs(array_filter($this->logs, fn (Log $log) => Anonymity::mayBeInformed(
					$subscription->getUserId(),
					$log->getMessageId(),
					$log->getUserId(),
					$poll->getOwner(),
					$poll->getAnonymous(),
				)));
				if ($subscription->getNotifyLogs() === []) {
					continue;
				}
				$notification = new NotificationMail($subscription);
				$notification->send();
			} catch (InvalidEmailAddress $e) {
				$this->logger->warning('Invalid or no email address for notification', [
					'recipient' => json_encode($subscription),
					'exception' => $e,
				]);
			} catch (\Exception $e) {
				$this->logger->error('Error sending notification', [
					'recipient' => json_encode($subscription),
					'exception' => $e,
				]);
				continue;
			}
		}

		foreach ($this->logs as $logItem) {
			$logItem->setProcessed(intval(microtime(true) * 1000));
			$this->logMapper->update($logItem);
			usleep(5000);
		}
	}

	public function sendInvitation(Share $share, SentResult &$sentResult = new SentResult()): SentResult {
		// Persons with an account are informed by a notification, even if they do not get a mail
		$isInformed = in_array($share->getType(), [Share::TYPE_USER, Share::TYPE_ADMIN, Share::TYPE_GROUP], true);

		foreach ($share->resolveUser()->getMembers() as $recipient) {
			$isSent = $this->sendPersonalMail(new InvitationMail($recipient->getId(), $share), $sentResult);
			$isInformed = $isInformed || $isSent;
		}

		if ($isInformed) {
			$this->setInvitationSent($share);
		}

		return $sentResult;
	}

	/**
	 * Confirm the registration to an external participant and send the personal link
	 */
	public function sendRegistration(Share $share): void {
		$this->sendPersonalMail(new RegistrationMail($share->getUserId(), $share->getPollIdOrFail()), new SentResult());
		$this->setInvitationSent($share);
	}

	/**
	 * Send the personal link to an external participant
	 *
	 * @param string $emailAddress Send the mail to this address instead of the stored one
	 */
	public function sendPersonalLink(Share $share, string $emailAddress = ''): SentResult {
		$sentResult = new SentResult();
		$this->sendPersonalMail(new PersonalLinkMail($share->getUserId(), $share->getPollIdOrFail(), $emailAddress), $sentResult);

		return $sentResult;
	}

	/**
	 * Inform somebody, that the own poll was deleted or has a new owner
	 *
	 * @param array $notification Parameters of the notification
	 */
	public function sendOwnerMail(array $notification): void {
		if ($this->userMapper->getUser($notification['recipient'])->getIsNoUser()) {
			// The account was deleted meanwhile
			return;
		}

		$this->sendPersonalMail(new OwnerMail(
			$notification['recipient'],
			$notification['objectValue'],
			$notification['msgId'],
			$notification['pollTitle'],
			$notification['actor'],
			$notification['newOwner'] ?? '',
		), new SentResult());
	}

	private function setInvitationSent(Share $share): void {
		$share->setInvitationSent(time());
		$this->shareMapper->update($share);
	}

	/**
	 * Send a mail containing a personal link and add the result to $sentResult
	 *
	 * @return bool true, if the mail was sent
	 */
	private function sendPersonalMail(MailBase $mail, SentResult $sentResult): bool {
		$recipient = $mail->getRecipient();

		try {
			$mail->send();
			$sentResult->AddSentMail($recipient);
			return true;
		} catch (InvalidEmailAddress $e) {
			$sentResult->AddAbortedMail($recipient, SentResult::INVALID_EMAIL_ADDRESS);
			$this->logger->warning('Invalid or no email address for {mail}', [
				'mail' => $mail::class,
				'recipient' => json_encode($recipient),
			]);

		} catch (\Exception $e) {
			$sentResult->AddAbortedMail($recipient);

			$this->logger->error('Error sending {mail}', [
				'mail' => $mail::class,
				'recipient' => json_encode($recipient),
				'exception' => $e,
			]);
		}

		return false;
	}

	public function sendAutoReminder(): void {
		$polls = $this->pollMapper->findAutoReminderPolls();

		foreach ($polls as $poll) {
			try {
				$this->processSharesForAutoReminder($poll);
			} catch (NoDeadLineException $e) {
				continue;
			}
		}
	}

	/**
	 * In strictly anonymous polls, not even the owner gets to know, who has voted
	 */
	private function hasSecretVoters(Poll $poll): bool {
		return $poll->getAnonymous() < 0;
	}

	/**
	 * Send a confirmation mail for the poll to all participants
	 */
	public function sendConfirmations(int $pollId): SentResult {
		$poll = $this->pollMapper->get($pollId)
			->request(Poll::PERMISSION_POLL_EDIT);
		$sentResult = new SentResult($this->hasSecretVoters($poll));

		$participants = $this->userMapper->getParticipants($pollId);

		foreach ($participants as $participant) {
			try {
				$this->sendConfirmationMail($participant, $pollId);
				$sentResult->AddSentMail($participant);
			} catch (InvalidEmailAddress $e) {
				$this->logger->warning('Invalid or no email address for confirmation', [
					'recipient' => json_encode($participant),
					'exception' => $e,
				]);
				$sentResult->AddAbortedMail($participant, SentResult::INVALID_EMAIL_ADDRESS);
			} catch (\Exception $e) {
				$this->logger->error('Error sending confirmation', [
					'recipient' => json_encode($participant),
					'exception' => $e,
				]);
				$sentResult->AddAbortedMail($participant);
			}
		}

		return $sentResult;
	}

	private function processSharesForAutoReminder(Poll $poll): void {
		$deadline = new ReminderDeadline($poll, $this->optionMapper);
		// Leave the shares untouched, as long as it is not the time to remind
		$deadline->getTimeLeft();

		$shares = $this->shareMapper->findByPollUnreminded($poll->getId(), remindedBefore: $deadline->getEarliestReminder());
		$isLocked = fn (Share $share): bool => (bool)$share->getLocked();

		// Locked participants cannot vote, therefore they are not reminded as a member of a group either
		$skipUserIds = [];
		foreach (array_filter($shares, $isLocked) as $share) {
			if ($share->getType() !== Share::TYPE_GROUP) {
				$skipUserIds[] = $share->getUserId();
			}
		}

		foreach ($shares as $share) {
			if ($isLocked($share) || in_array($share->getType(), [Share::TYPE_TEAM, Share::TYPE_CONTACTGROUP])) {
				continue;
			}

			$this->sendAutoReminderToRecipients($share, $poll, $skipUserIds);
			$share->setReminderSent(time());
			$this->shareMapper->update($share);
		}
	}

	private function sendConfirmationMail(UserBase $participant, int $pollId): void {
		$confirmation = new ConfirmationMail($participant->getId(), $pollId);
		$confirmation->send();
	}

	/**
	 * @param string[] $skipUserIds Users, who do not get a reminder (anymore), extended by the recipients of this share
	 */
	private function sendAutoReminderToRecipients(Share $share, Poll $poll, array &$skipUserIds): void {
		foreach ($share->resolveUser()->getMembers() as $recipient) {
			if (in_array($recipient->getId(), $skipUserIds, true)) {
				continue;
			}
			$skipUserIds[] = $recipient->getId();

			$reminder = new ReminderMail(
				$recipient->getId(),
				$poll->getId()
			);

			try {
				$reminder->send();
				$this->logger->info('Reminder sent', [
					'recipient' => json_encode($recipient),
					'pollId' => $poll->getId(),
				]);
			} catch (InvalidEmailAddress $e) {
				$this->logger->warning('Invalid or missing email address for sending out reminder', [
					'pollId' => $poll->getid(),
					'shareId' => $share->getId()
				]);
			} catch (\Exception $e) {
				$this->logger->error('Error sending reminder', [
					'share' => json_encode($share),
					'exception' => $e
				]);
			}
		}
	}
}
