<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Event;

use OCA\Polls\Db\Share;

class ShareRegistrationEvent extends ShareEvent {
	public function __construct(
		protected Share $share,
		private int $publicShareId,
	) {
		parent::__construct($share);
		$this->eventId = self::REGISTRATION;
	}

	/**
	 * Guests get their identity with the registration, the session still belongs to the public share
	 */
	public function getActor(): string {
		return $this->share->getUserId();
	}

	/**
	 * Id of the public share, which was used to get access
	 */
	public function getPublicShareId(): int {
		return $this->publicShareId;
	}
}
