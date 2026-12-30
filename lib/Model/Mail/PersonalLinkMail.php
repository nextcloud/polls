<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model\Mail;

/**
 * Sent on request of external participants, who want to have their personal link at hand
 */
class PersonalLinkMail extends MailBase {
	/**
	 * @param string $emailAddress Send the mail to this address instead of the stored one
	 */
	public function __construct(
		string $recipientId,
		int $pollId,
		string $emailAddress = '',
	) {
		parent::__construct($recipientId, $pollId);

		if ($emailAddress !== '') {
			$this->recipient = $this->recipient->withEmailAddress($emailAddress);
		}
	}

	protected function getSubject(): string {
		return $this->l10n->t('Your personal link to the poll "%s"', $this->poll->getTitle());
	}

	protected function getFooter(): string {
		return $this->l10n->t('This email is sent to you, because the personal link to this poll was requested for your email address. If you did not request it, you can ignore this email.');
	}

	protected function buildBody(): void {
		$this->emailTemplate->addBodyText(str_replace(
			'{title}',
			$this->poll->getTitle(),
			$this->l10n->t('Here is your personal link to the poll "{title}". Use it to return to the poll and to change your answers, on any device.')
		));

		$this->addPersonalLink();
	}
}
