<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model\Mail;

/**
 * Sent to external participants after they registered via a public link
 */
class RegistrationMail extends MailBase {
	protected function getSubject(): string {
		return $this->l10n->t('Your participation in the poll "%s"', $this->poll->getTitle());
	}

	protected function getFooter(): string {
		return $this->l10n->t('This email is sent to you, because your email address was entered when registering for this poll. Your name and your email address are recorded in this poll. If you want to get removed from this poll, contact the site administrator or the initiator of this poll.');
	}

	protected function buildBody(): void {
		$this->emailTemplate->addBodyText(str_replace(
			['{owner}', '{title}'],
			[$this->owner->getDisplayName(), $this->poll->getTitle()],
			$this->l10n->t('You are taking part in the poll "{title}" by {owner}. Use your personal link to return to the poll and to change your answers, on any device.')
		));

		$this->emailTemplate->addBodyText($this->getRichDescription(), $this->poll->getDescription());

		$this->addPersonalLink();
	}
}
