<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Notification;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Model\User\Console;
use OCA\Polls\Model\User\Ghost;
use OCA\Polls\Service\NotificationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;
use Psr\Log\LoggerInterface;

class Notifier implements INotifier {
	public const NOTIFY_POLL_DELETED_BY_OTHER = 'deletePollByOther';
	public const NOTIFY_POLL_ARCHIVED_BY_OTHER = 'softDeletePollByOther';
	public const NOTIFY_POLL_RESTORED_BY_OTHER = 'restorePollByOther';
	public const NOTIFY_POLL_RECEIVED = 'pollReceived';
	public const NOTIFY_POLL_TAKEOVER = 'takeOverPoll';
	public const NOTIFY_POLL_CHANGED_OWNER = 'PollChangedOwner';
	public const NOTIFY_INVITATION = 'invitation';
	private const SUBJECT_PARSED = 'parsedSubject';
	private const SUBJECT_RICH = 'richSubject';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected IFactory $l10nFactory,
		protected IURLGenerator $urlGenerator,
		protected PollMapper $pollMapper,
		private UserMapper $userMapper,
		private NotificationService $notificationService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Identifier of the notifier, only use [a-z0-9_]
	 */
	public function getID(): string {
		return Application::APP_ID;
	}

	/**
	 * Returns the subject parameters
	 * Since 8.0.0 we changed the structure of the parameters
	 *
	 * @return string[]
	 */
	private function extractParameters(INotification $notification): array {
		$parameters = $notification->getSubjectParameters();

		// old array - deprecated since v8.0.0
		if (isset($parameters['pollTitle']) && is_array($parameters['pollTitle'])) {
			return $parameters['pollTitle'];
		}

		// new array - since v8.0.0
		if (isset($parameters['poll']) && is_array($parameters['poll'])) {
			return $parameters['poll'];
		}

		// flat array, created by NotificationService
		if ($notification->getObjectType() === 'poll' && $parameters !== []) {
			return $parameters;
		}

		throw new UnknownNotificationException('Invalid parameters for Poll notification');
	}

	/**
	 * Extracts the poll from the notification
	 *
	 * @return Poll|null null, if the notification is about the deletion of the poll
	 * @throws DoesNotExistException
	 */
	private function extractPoll(INotification $notification): ?Poll {
		if ($notification->getSubject() === self::NOTIFY_POLL_DELETED_BY_OTHER) {
			// A deleted poll can't be loaded anymore, rely on the parameters in this case
			return null;
		}

		if ($notification->getObjectType() !== 'poll') {
			// probably an 'activity_notification' notification
			$pollId = $this->extractParameters($notification)['id'] ?? null;
		} else {
			$pollId = $notification->getObjectId();
		}
		return $this->pollMapper->get(intval($pollId));
	}

	/**
	 * Human readable name describing the notifier
	 */
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Polls');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			// not for polls, don't bother me
			throw new UnknownNotificationException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);

		$notification->setIcon(
			$this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->imagePath(Application::APP_ID, 'polls-dark.svg')
			)
		);

		$parameters = $this->extractParameters($notification);

		try {
			$poll = $this->extractPoll($notification);
		} catch (DoesNotExistException $e) {
			$this->logger->info('Notification silently removed, poll not found', [
				'notification' => $notification->getObjectId(),
				'error' => $e->getMessage(),
			]);
			$this->notificationService->removeNotification($notification);
			return $notification;
		}

		$actorId = $parameters['actor'] ?? '';
		if ($actorId === '') {
			// The actor is unknown, don't attribute the action to someone else
			$actorName = $l->t('Someone');
			$actorParameter = ['type' => 'highlight', 'id' => 'unknown', 'name' => $actorName];
		} else {
			$actor = $this->userMapper->getUser($actorId);

			if ($actor instanceof Ghost) {
				// no valid actor, withdraw notification
				$this->logger->info('Notification silently removed, actor not found', [
					'notification' => $notification->getObjectId(),
					'actorId' => $actorId,
				]);
				$this->notificationService->removeNotification($notification);
				return $notification;
			}
			if ($actor instanceof Console) {
				$actor->setLanguageCode($languageCode);
			}
			$actorName = $actor->getDisplayName();
			$actorParameter = $actor->getRichObjectString();
		}

		$pollTitle = $poll?->getTitle() ?? $parameters['pollTitle'];
		if ($poll !== null) {
			$notification->setLink($poll->getVoteUrl());
		}

		// TODO: tidy subjects and parameters
		$subjects = match ($notification->getSubject()) {
			self::NOTIFY_INVITATION => [
				self::SUBJECT_PARSED => $l->t('%s invited you to a poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} has invited you to the poll "%s".', $pollTitle),
			],
			self::NOTIFY_POLL_TAKEOVER => [
				self::SUBJECT_PARSED => $l->t('%s took over your poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} took over your poll "%s" and is the new owner.', $pollTitle),
			],
			self::NOTIFY_POLL_CHANGED_OWNER => [
				self::SUBJECT_PARSED => $l->t('%s is the new owner of your poll.', $parameters['newOwner']),
				self::SUBJECT_RICH => $l->t('{actor} transferred your poll "%s" to {newOwner}. You are no more the owner.', $pollTitle),
			],
			self::NOTIFY_POLL_DELETED_BY_OTHER => [
				self::SUBJECT_PARSED => $l->t('%s deleted your poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} deleted your poll "%s".', $pollTitle),
			],
			self::NOTIFY_POLL_ARCHIVED_BY_OTHER => [
				self::SUBJECT_PARSED => $l->t('%s archived your poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} archived your poll "%s".', $pollTitle),
			],
			self::NOTIFY_POLL_RESTORED_BY_OTHER => [
				self::SUBJECT_PARSED => $l->t('%s restored your poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} restored your poll "%s".', $pollTitle),
			],
			self::NOTIFY_POLL_RECEIVED => [
				self::SUBJECT_PARSED => $l->t('%s made you the owner of a poll', $actorName),
				self::SUBJECT_RICH => $l->t('{actor} made you the owner of the poll "%s".', $pollTitle),
			],
			// Unknown subject => Unknown notification => throw
			default => throw new UnknownNotificationException(),
			// for debugging purposes, uncomment to see the default subject
			// default => [
			// 	self::SUBJECT_PARSED => $l->t('ohoh ', $actor->getDisplayName()),
			// 	self::SUBJECT_RICH => $l->t('{actor} unknown notification "%s".', $pollTitle),
			// ],
		};

		switch ($notification->getSubject()) {
			case self::NOTIFY_POLL_CHANGED_OWNER:
				$newOwner = $this->userMapper->getUser($parameters['newOwner']);
				// overwrite the subject with the new owner
				$notification->setParsedSubject(
					$l->t('%s is the new owner of your poll.', $newOwner->getDisplayName())
				);

				$notification->setRichSubject(
					$subjects[self::SUBJECT_RICH],
					[
						'actor' => $actorParameter,
						'newOwner' => $newOwner->getRichObjectString(),
					]
				);
				break;

			default:
				$notification->setParsedSubject($subjects[self::SUBJECT_PARSED]);
				$notification->setRichSubject(
					$subjects[self::SUBJECT_RICH],
					[
						'actor' => $actorParameter,
					]
				);
				break;
		}

		return $notification;
	}
}
