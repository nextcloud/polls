<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model\Mail;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\Poll;
use OCA\Polls\Notification\Notifier;

/**
 * Inform somebody, that the own poll was deleted or has a new owner
 * The recipient has possibly no access anymore, so the mail does not link to the poll
 */
class OwnerMail extends MailBase {
	protected const TEMPLATE_CLASS = Application::APP_ID . '.Owner';

	/** Notifications, which are additionally sent by mail */
	public const MESSAGE_IDS = [
		Notifier::NOTIFY_POLL_DELETED_BY_OTHER,
		Notifier::NOTIFY_POLL_TAKEOVER,
		Notifier::NOTIFY_POLL_CHANGED_OWNER,
	];

	/**
	 * @param string $messageId One of MESSAGE_IDS
	 */
	public function __construct(
		string $recipientId,
		int $pollId,
		private string $messageId,
		private string $pollTitle,
		private string $actorId,
		private string $newOwnerId = '',
	) {
		parent::__construct($recipientId, $pollId);
	}

	/**
	 * The poll is possibly deleted already
	 */
	protected function getPoll(int $pollId): Poll {
		$poll = new Poll();
		$poll->setId($pollId);
		$poll->setTitle($this->pollTitle);
		$poll->setOwner($this->recipientId);
		return $poll;
	}

	protected function getSubject(): string {
		return match ($this->messageId) {
			Notifier::NOTIFY_POLL_DELETED_BY_OTHER => $this->l10n->t('%s deleted your poll', $this->getActorName()),
			Notifier::NOTIFY_POLL_TAKEOVER => $this->l10n->t('%s took over your poll', $this->getActorName()),
			default => $this->l10n->t('%s is the new owner of your poll.', $this->getNewOwnerName()),
		};
	}

	protected function buildBody(): void {
		$text = match ($this->messageId) {
			Notifier::NOTIFY_POLL_DELETED_BY_OTHER => $this->l10n->t('{actor} deleted your poll "%s".', $this->pollTitle),
			Notifier::NOTIFY_POLL_TAKEOVER => $this->l10n->t('{actor} took over your poll "%s" and is the new owner.', $this->pollTitle),
			default => $this->l10n->t('{actor} transferred your poll "%s" to {newOwner}. You are no more the owner.', $this->pollTitle),
		};
		$this->emailTemplate->addBodyText(strtr($text, [
			'{actor}' => $this->getActorName(),
			'{newOwner}' => $this->getNewOwnerName(),
		]));
	}

	protected function getFooter(): string {
		return $this->l10n->t('This email is sent to you, because you were the owner of this poll.');
	}

	private function getActorName(): string {
		if ($this->actorId === '') {
			return $this->l10n->t('Someone');
		}
		return $this->getUser($this->actorId)->getDisplayName();
	}

	private function getNewOwnerName(): string {
		return $this->getUser($this->newOwnerId)->getDisplayName();
	}
}
