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
use OCA\Polls\Db\Vote;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Event\OptionUpdatedEvent;
use OCA\Polls\Event\PollOptionReorderedEvent;
use OCA\Polls\Exceptions\ForbiddenException;
use OCA\Polls\Exceptions\InsufficientAttributesException;
use OCA\Polls\Model\Sequence;
use OCA\Polls\Model\SequenceUnit;
use OCA\Polls\Model\SimpleOption;
use OCA\Polls\Service\OptionService;
use OCA\Polls\Tests\Unit\RecordsEvents;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCA\Polls\UserSession;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

class OptionServiceTest extends UnitTestCase {
	use RecordsEvents;

	private OptionService $optionService;
	private PollMapper $pollMapper;

	private Poll $textPoll;
	private Poll $datePoll;
	private Poll $foreignDatePoll;
	private Option $textOption;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('admin'));
		Server::get(UserSession::class)->cleanSession();

		$this->optionService = Server::get(OptionService::class);
		$this->pollMapper = Server::get(PollMapper::class);

		// Text poll owned by admin, private, open
		$poll = $this->fm->instance('OCA\Polls\Db\Poll');
		$poll->setOwner('admin');
		$poll->setType(Poll::TYPE_TEXT);
		$poll->setAccess(Poll::ACCESS_PRIVATE);
		$poll->setExpire(0);
		$this->textPoll = $this->pollMapper->insert($poll);

		// Date poll owned by admin, private, open
		$datePoll = $this->fm->instance('OCA\Polls\Db\Poll');
		$datePoll->setOwner('admin');
		$datePoll->setType(Poll::TYPE_DATE);
		$datePoll->setAccess(Poll::ACCESS_PRIVATE);
		$datePoll->setExpire(0);
		$this->datePoll = $this->pollMapper->insert($datePoll);

		// Date poll owned by another user, private, open, not shared with admin
		$foreignDatePoll = $this->fm->instance('OCA\\Polls\\Db\\Poll');
		$foreignDatePoll->setOwner('foreignUser');
		$foreignDatePoll->setType(Poll::TYPE_DATE);
		$foreignDatePoll->setAccess(Poll::ACCESS_PRIVATE);
		$foreignDatePoll->setExpire(0);
		$this->foreignDatePoll = $this->pollMapper->insert($foreignDatePoll);

		// Pre-existing text option for update/delete/confirm/reorder tests
		$this->textOption = $this->optionService->add(
			$this->textPoll->getId(),
			(new SimpleOption())->setText('Initial option')
		);
	}

	protected function tearDown(): void {
		parent::tearDown();
		// Options are deleted when their poll is deleted
		try {
			$this->pollMapper->delete($this->textPoll);
		} catch (\Exception) {
		}
		try {
			$this->pollMapper->delete($this->datePoll);
		} catch (\Exception) {
		}
		try {
			$this->pollMapper->delete($this->foreignDatePoll);
		} catch (\Exception) {
		}
	}

	// --- add ---

	public function testAddTextOptionToTextPoll(): void {
		$option = $this->optionService->add(
			$this->textPoll->getId(),
			(new SimpleOption())->setText('New Option')
		);
		$this->assertInstanceOf(Option::class, $option);
		$this->assertSame('New Option', $option->getPollOptionText());
		$this->assertSame($this->textPoll->getId(), $option->getPollId());
	}

	public function testAddDateOptionToDatePoll(): void {
		$timestamp = strtotime('2027-06-15 12:00:00 UTC');
		$option = $this->optionService->add(
			$this->datePoll->getId(),
			(new SimpleOption())->setDateTime($timestamp)
		);
		$this->assertInstanceOf(Option::class, $option);
		$this->assertSame($this->datePoll->getId(), $option->getPollId());
		$this->assertSame($timestamp, $option->getTimestamp());
	}

	// --- addBulk ---

	public function testAddBulkAddsMultipleOptions(): void {
		$bulkText = implode(PHP_EOL, ['Bulk A', 'Bulk B', 'Bulk C']);
		$options = $this->optionService->addBulk($this->textPoll->getId(), $bulkText);
		// setUp created 1 option; addBulk adds 3 more → at least 4
		$this->assertGreaterThanOrEqual(4, count($options));
	}

	public function testAddBulkDeduplicates(): void {
		$countBefore = count($this->optionService->list($this->textPoll->getId()));
		$bulkText = implode(PHP_EOL, ['Unique One', 'Unique One']);
		$this->optionService->addBulk($this->textPoll->getId(), $bulkText);
		$countAfter = count($this->optionService->list($this->textPoll->getId()));
		// array_unique in addBulk means only 1 new option added despite 2 lines
		$this->assertSame($countBefore + 1, $countAfter);
	}

	/**
	 * The limits apply to the automatic vote too, the options are added anyway
	 */
	#[DataProvider('limitProvider')]
	public function testAutomaticVoteRespectsLimits(int $voteLimit, int $optionLimit, int $expectedVotes): void {
		$this->datePoll->setVoteLimit($voteLimit);
		$this->datePoll->setOptionLimit($optionLimit);
		$this->pollMapper->update($this->datePoll);
		$pollId = $this->datePoll->getId();

		$this->optionService->addWithSequenceAndAutoVote(
			$pollId,
			(new SimpleOption())->setDateTime('2030-01-01T10:00:00+00:00'),
			true,
			new Sequence(new SequenceUnit(SequenceUnit::REPETITION_DAY), 1, 2),
		);

		$votes = array_filter(
			Server::get(VoteMapper::class)->findByPoll($pollId),
			fn (Vote $vote): bool => $vote->getVoteAnswer() === Vote::VOTE_YES,
		);
		$this->assertCount(3, $this->optionService->list($pollId));
		$this->assertCount($expectedVotes, $votes);
	}

	/**
	 * A deleted option gets back its votes, when it is added again
	 */
	public function testAutomaticVoteRespectsRestoredVotes(): void {
		$this->textPoll->setOptionLimit(1);
		$this->pollMapper->update($this->textPoll);
		$voteMapper = Server::get(VoteMapper::class);
		$vote = $this->textOption->getNewVote('otherUser');
		$vote->setVoteAnswer(Vote::VOTE_YES);
		$voteMapper->insert($vote);
		$this->optionService->delete($this->textOption->getId());

		$this->optionService->add($this->textPoll->getId(), (new SimpleOption())->setText('Initial option'), true);

		$this->assertSame([], $voteMapper->findByPollAndUser($this->textPoll->getId(), 'admin'));
	}

	public static function limitProvider(): array {
		return [
			'no limit' => [0, 0, 3],
			'votes per participant' => [2, 0, 2],
			'votes per option' => [0, 1, 3],
		];
	}

	// --- list ---

	public function testListReturnsOptionsForPoll(): void {
		$options = $this->optionService->list($this->textPoll->getId());
		$this->assertNotEmpty($options);
		foreach ($options as $option) {
			$this->assertSame($this->textPoll->getId(), $option->getPollId());
		}
	}

	public function testListReturnsEmptyArrayForPollWithNoOptions(): void {
		$options = $this->optionService->list($this->datePoll->getId());
		$this->assertIsArray($options);
		$this->assertEmpty($options);
	}

	// --- update ---

	public function testUpdateTextOptionChangesText(): void {
		$updated = $this->optionService->update($this->textOption->getId(), 'Updated Text');
		$this->assertSame('Updated Text', $updated->getPollOptionText());
	}

	public function testUpdateTextOptionThrowsOnEmptyText(): void {
		$this->expectException(InsufficientAttributesException::class);
		$this->optionService->update($this->textOption->getId(), '');
	}

	// --- delete / restore ---

	public function testDeleteSetsDeletedTimestamp(): void {
		$deleted = $this->optionService->delete($this->textOption->getId());
		$this->assertGreaterThan(0, $deleted->getDeleted());
	}

	public function testRestoreClearsDeletedTimestamp(): void {
		$this->optionService->delete($this->textOption->getId());
		$restored = $this->optionService->delete($this->textOption->getId(), true);
		$this->assertSame(0, $restored->getDeleted());
	}

	// --- confirm ---

	public function testConfirmOptionOnExpiredPoll(): void {
		// Poll must be expired for confirm permission
		$this->textPoll->setExpire(time() - 3600);
		$this->pollMapper->update($this->textPoll);

		// Bust OptionService poll cache: load datePoll so the next call for textPoll
		// causes a cache miss and re-reads the updated expire from DB
		$this->optionService->list($this->datePoll->getId());

		$confirmed = $this->optionService->confirm($this->textOption->getId());
		$this->assertGreaterThan(0, $confirmed->getConfirmed());

		// Restore: re-open the poll for tearDown
		$this->textPoll->setExpire(0);
		$this->pollMapper->update($this->textPoll);
	}

	public function testConfirmTogglesConfirmation(): void {
		$this->textPoll->setExpire(time() - 3600);
		$this->pollMapper->update($this->textPoll);

		// Bust OptionService poll cache so updated expire is read from DB
		$this->optionService->list($this->datePoll->getId());

		$this->optionService->confirm($this->textOption->getId()); // confirm
		$unconfirmed = $this->optionService->confirm($this->textOption->getId()); // toggle back
		$this->assertSame(0, $unconfirmed->getConfirmed());

		$this->textPoll->setExpire(0);
		$this->pollMapper->update($this->textPoll);
	}

	// --- reorder ---

	public function testReorderChangesOptionOrder(): void {
		$second = $this->optionService->add(
			$this->textPoll->getId(),
			(new SimpleOption())->setText('Second Option')
		);

		// Swap order: second first, initial second
		$reordered = $this->optionService->reorder($this->textPoll->getId(), [
			['id' => $second->getId()],
			['id' => $this->textOption->getId()],
		]);

		$this->assertCount(2, $reordered);
		$orderById = [];
		foreach ($reordered as $opt) {
			$orderById[$opt->getId()] = $opt->getOrder();
		}
		$this->assertSame(1, $orderById[$second->getId()]);
		$this->assertSame(2, $orderById[$this->textOption->getId()]);
	}

	// --- shift ---

	public function testReorderDispatchesASingleReorderEvent(): void {
		$first = $this->optionService->add($this->textPoll->getId(), (new SimpleOption())->setText('First'));
		$second = $this->optionService->add($this->textPoll->getId(), (new SimpleOption())->setText('Second'));
		$reorder = fn () => $this->optionService->reorder($this->textPoll->getId(), [
			['id' => $second->getId()],
			['id' => $first->getId()],
		]);

		$this->assertCount(1, $this->recordEvents(PollOptionReorderedEvent::class, $reorder));
		$this->assertCount(0, $this->recordEvents(OptionUpdatedEvent::class, $reorder));
	}

	public function testShiftMovesDateOptions(): void {
		$timestamp = strtotime('2027-06-15 12:00:00 UTC');
		$this->optionService->add(
			$this->datePoll->getId(),
			(new SimpleOption())->setDateTime($timestamp)
		);

		$shifted = $this->optionService->shift($this->datePoll->getId(), 1, 'day');

		$this->assertCount(1, $shifted);
		$this->assertSame(strtotime('+1 day', $timestamp), reset($shifted)->getTimestamp());
	}

	/**
	 * The votes belong to the date and not to the position of an option
	 */
	public function testShiftKeepsVotesForTheSameDate(): void {
		$pollId = $this->datePoll->getId();
		$add = fn (string $date): Option => $this->optionService->add($pollId, (new SimpleOption())->setDateTime(strtotime($date)));
		$add('2027-02-01 10:00:00 UTC');
		$this->vote($add('2027-02-08 10:00:00 UTC'), 'polls_voter_kept');
		$this->vote($add('2027-02-15 10:00:00 UTC'), 'polls_voter_kept');
		// This date does not exist anymore after shifting
		$this->vote(Server::get(OptionMapper::class)->findByPoll($pollId)[0], 'polls_voter_lost');

		$options = array_values($this->optionService->shift($pollId, 1, 'week'));

		$this->assertSame([1, 1, 0], array_map(fn (Option $option): int => $option->getVotesYes(), $options));
	}

	/**
	 * The time zone of the user, who shifts the dates, must not make a difference
	 */
	#[DataProvider('timeZones')]
	public function testShiftKeepsVotesInOtherTimeZones(string $timeZone): void {
		$pollId = $this->datePoll->getId();
		$add = fn (string $date, string $duration): Option => $this->optionService->add($pollId, (new SimpleOption())->setDateTime($date)->setInterval($duration));
		$add('2027-02-01T18:00:00+01:00', 'PT2H');
		$this->vote($add('2027-02-08T18:00:00+01:00', 'PT2H'));
		// Same start with another duration is another question
		$add('2027-02-15T18:00:00+01:00', 'PT2H');
		$this->vote($add('2027-02-22T18:00:00+01:00', 'PT3H'));
		Server::get(UserSession::class)->setClientTimeZone($timeZone);

		$votes = fn (array $options): array => array_map(fn (Option $option): int => $option->getVotesYes(), array_values($options));
		$this->assertSame([1, 0, 0, 0], $votes($this->optionService->shift($pollId, 1, 'week')));
		$this->assertSame([0, 1, 0, 1], $votes($this->optionService->shift($pollId, -1, 'week')));
	}

	/**
	 * A deleted date stays in the database for some hours
	 */
	#[DataProvider('timeZones')]
	public function testShiftToDeletedDate(string $timeZone): void {
		$pollId = $this->datePoll->getId();
		$add = fn (string $date): Option => $this->optionService->add($pollId, (new SimpleOption())->setDateTime($date));
		$add('2027-02-01T18:00:00+01:00');
		$deleted = $add('2027-02-08T18:00:00+01:00');
		$this->vote($deleted);
		$this->optionService->delete($deleted->getId());
		Server::get(UserSession::class)->setClientTimeZone($timeZone);

		$shifted = array_values($this->optionService->shift($pollId, 1, 'week'));

		$this->assertCount(1, $shifted);
		$this->assertSame(strtotime('2027-02-08T18:00:00+01:00'), $shifted[0]->getTimestamp());
		$this->assertSame(1, $shifted[0]->getVotesYes());
	}

	/**
	 * The same date is the same question, regardless of the time zone it was added from
	 */
	#[DataProvider('dateNotations')]
	public function testAddSameDateAgain(string $date): void {
		$pollId = $this->datePoll->getId();
		$add = fn (string $date, string $duration): Option => $this->optionService->add($pollId, (new SimpleOption())->setDateTime($date)->setInterval($duration));
		$option = $add('2027-02-08T18:00:00+01:00', 'PT2H');
		$this->vote($option);

		// Still existing
		$this->assertSame($option->getId(), $add($date, 'PT2H')->getId());
		// Deleted, but not purged
		$this->optionService->delete($option->getId());
		$this->assertSame($option->getId(), $add($date, 'PT2H')->getId());
		// Purged
		Server::get(OptionMapper::class)->delete($option);
		$add($date, 'PT2H');
		// Another duration is another question
		$add($date, 'PT3H');

		$options = array_values($this->optionService->list($pollId));
		$votes = array_map(fn (Option $option): int => $option->getVotesYes(), $options);
		sort($votes);
		$this->assertSame([0, 1], $votes);
	}

	public static function dateNotations(): array {
		return [['2027-02-08T18:00:00+01:00'], ['2027-02-08T17:00:00+00:00'], ['2027-02-08T12:00:00-05:00']];
	}

	public static function timeZones(): array {
		return [['Europe/Berlin'], ['UTC'], ['America/New_York']];
	}

	public function testUpdateDeniedWithVotes(): void {
		$this->vote($this->textOption);
		$text = $this->textOption->getPollOptionText();
		// Nothing changed, the votes are kept
		$this->assertSame($text, $this->optionService->update($this->textOption->getId(), $text)->getPollOptionText());

		$this->expectException(ForbiddenException::class);
		$this->optionService->update($this->textOption->getId(), 'Updated Text');
	}

	private function vote(Option $option, string $userId = 'polls_voter'): void {
		$vote = $option->getNewVote($userId);
		$vote->setVoteAnswer(Vote::VOTE_YES);
		Server::get(VoteMapper::class)->insert($vote);
	}

	public function testShiftDeniedWithoutEditPermission(): void {
		$this->expectException(ForbiddenException::class);
		$this->optionService->shift($this->foreignDatePoll->getId(), 1, 'day');
	}
}
