<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model;

use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Exceptions\NoDeadLineException;

/**
 * Determines, if and when the participants of a poll get reminded automatically
 */
class ReminderDeadline {
	private int $timestamp;

	/**
	 * @throws NoDeadLineException if the poll has neither an expiration nor dates
	 */
	public function __construct(
		private Poll $poll,
		OptionMapper $optionMapper,
	) {
		if ($poll->getExpire()) {
			$this->timestamp = $poll->getExpire();
			return;
		}

		// use lowest date option as reminder deadline threshold
		$minDate = $poll->getType() === Poll::TYPE_DATE ? $optionMapper->getMinDate($poll->getId()) : false;
		if ($minDate === false) {
			throw new NoDeadLineException();
		}
		$this->timestamp = $minDate;
	}

	public function getTimestamp(): int {
		return $this->timestamp;
	}

	/**
	 * Reminders sent before this time belong to a former deadline
	 */
	public function getEarliestReminder(): int {
		return $this->timestamp - Poll::TWO_DAYS;
	}

	/**
	 * Upper limit of the time left in seconds
	 *
	 * @throws NoDeadLineException if it is not the time to remind
	 */
	public function getTimeLeft(): int {
		$timeLeft = $this->timestamp - time();
		$runtime = $this->timestamp - $this->poll->getCreated();

		if ($timeLeft > 0 && $timeLeft < Poll::TWO_DAYS && $runtime > Poll::FIVE_DAYS) {
			return Poll::TWO_DAYS;
		}

		if ($timeLeft > 0 && $timeLeft < Poll::ONE_AND_HALF_DAY && $runtime > Poll::TWO_DAYS) {
			return Poll::ONE_AND_HALF_DAY;
		}
		throw new NoDeadLineException();
	}
}
