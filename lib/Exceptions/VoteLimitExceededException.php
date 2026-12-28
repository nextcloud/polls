<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Exceptions;

use OCP\AppFramework\Http;

class VoteLimitExceededException extends Exception {
	/** The option already has the maximum count of "yes" votes */
	public const REASON_OPTION_LIMIT = 'optionLimit';
	/** The user already used all of their "yes" votes */
	public const REASON_VOTE_LIMIT = 'voteLimit';

	/**
	 * @param self::REASON_* $reason
	 */
	public function __construct(
		private string $reason,
	) {
		parent::__construct(
			$reason === self::REASON_OPTION_LIMIT ? 'Option limit exceeded' : 'Vote limit exceeded',
			Http::STATUS_CONFLICT,
		);
	}

	public function getReason(): string {
		return $this->reason;
	}
}
