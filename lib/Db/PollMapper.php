<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Db;

use OCA\Polls\Helper\SqlHelper;
use OCA\Polls\UserSession;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Search\ISearchQuery;

/**
 * @template-extends QBMapper<Poll>
 */
class PollMapper extends QBMapper {
	public const TABLE = Poll::TABLE;
	private const DELETE_CHUNK_SIZE = 1000;
	public const CONCAT_SEPARATOR = ',';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		IDBConnection $db,
		private UserSession $userSession,
	) {
		parent::__construct($db, Poll::TABLE, Poll::class);
	}

	/**
	 * Get active poll without any joins for backend operations
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException if more than one result
	 * @return Poll
	 */
	public function get(int $id): Poll {
		$qb = $this->buildQuery();
		$qb->where($qb->expr()->eq(self::TABLE . '.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @return Poll[]
	 */
	public function findAutoReminderPolls(): array {
		$autoReminderSearchString = '%"autoReminder":true%';
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->like('misc_settings', $qb->createNamedParameter($autoReminderSearchString, IQueryBuilder::PARAM_STR)))
			->andwhere($qb->expr()->eq('deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @return Poll[]
	 */
	public function findForMe(string $userId): array {
		$qb = $this->buildQuery(detailed: false);
		$qb->where($qb->expr()->eq(self::TABLE . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)))
			->orWhere($qb->expr()->eq(self::TABLE . '.owner', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntities($qb);
	}

	/**
	 * Find all polls the given user could have access to. The permissions
	 * of the found polls have to be checked afterwards.
	 *
	 * @param string $userId the user to find polls for
	 * @param string[] $groupIds ids of all groups the user is member of
	 * @param int $sharePollId id of the poll the user accessed via a share token, 0 if none
	 * @return Poll[]
	 */
	public function findAccessCandidates(string $userId, array $groupIds, int $sharePollId = 0): array {
		$qb = $this->buildQuery(detailed: false);
		$qb->where($this->getAccessCandidates($qb, $userId, $groupIds, $sharePollId))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq(self::TABLE . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq(self::TABLE . '.owner', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)),
			));
		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @return Poll[]
	 */
	public function listByOwner(string $userId): array {
		$qb = $this->buildQuery(detailed: false);
		$qb->where($qb->expr()->eq(self::TABLE . '.owner', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntities($qb);
	}

	/**
	 * Search in all polls the given user could have access to. The permissions
	 * of the found polls have to be checked afterwards.
	 *
	 * @param ISearchQuery $query the search query
	 * @param string $userId the user to find polls for
	 * @param string[] $groupIds ids of all groups the user is member of
	 * @param int $sharePollId id of the poll the user accessed via a share token, 0 if none
	 * @return Poll[]
	 */
	public function search(ISearchQuery $query, string $userId, array $groupIds, int $sharePollId = 0): array {
		$qb = $this->buildQuery(detailed: false);
		$qb->where($qb->expr()->eq(self::TABLE . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)))
			->andWhere($this->getAccessCandidates($qb, $userId, $groupIds, $sharePollId))
			->andWhere($qb->expr()->orX(
				...array_map(function (string $token) use ($qb) {
					return $qb->expr()->orX(
						$qb->expr()->iLike(
							self::TABLE . '.title',
							$qb->createNamedParameter('%' . $this->db->escapeLikeParameter($token) . '%', IQueryBuilder::PARAM_STR),
							IQueryBuilder::PARAM_STR
						),
						$qb->expr()->iLike(
							self::TABLE . '.description',
							$qb->createNamedParameter('%' . $this->db->escapeLikeParameter($token) . '%', IQueryBuilder::PARAM_STR),
							IQueryBuilder::PARAM_STR
						)
					);
				}, explode(' ', $query->getTerm()))
			));
		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if not found
	 * @return Poll[]
	 */
	public function findForAdmin(string $userId): array {
		$qb = $this->buildQuery(detailed: false);
		$qb->where($qb->expr()->neq(self::TABLE . '.owner', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));

		return $this->findEntities($qb);
	}

	/**
	 * Archive polls per timestamp
	 */
	public function archiveExpiredPolls(int $offset): int {
		$archiveDate = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('deleted', $qb->createNamedParameter($archiveDate))
			->where($qb->expr()->lt('expire', $qb->createNamedParameter($offset)))
			->andWhere($qb->expr()->gt('expire', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * Delete polls per deletion timestamp
	 *
	 * @param callable(int, string, string): void $onDeleted called with the id, the owner and the title of every deleted poll
	 */
	public function deleteArchivedPolls(int $offset, callable $onDeleted): int {
		return $this->deleteEach(static function (IQueryBuilder $qb) use ($offset): void {
			$qb->andWhere($qb->expr()->lt('deleted', $qb->createNamedParameter($offset, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gt('deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)));
		}, $onDeleted);
	}

	/**
	 * Archive polls per timestamp
	 */
	public function setLastInteraction(int $pollId): void {
		$timestamp = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('last_interaction', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pollId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Delete polls of named owner
	 *
	 * @param callable(int, string, string): void $onDeleted called with the id, the owner and the title of every deleted poll
	 */
	public function deleteByUserId(string $userId, callable $onDeleted): void {
		$this->deleteEach(static function (IQueryBuilder $qb) use ($userId): void {
			$qb->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)));
		}, $onDeleted);
	}

	/**
	 * Delete polls one by one, so exactly the deleted polls are reported.
	 * The candidates are read in chunks to limit the memory usage.
	 *
	 * @param callable(IQueryBuilder): void $addConditions
	 * @param callable(int, string, string): void $onDeleted
	 */
	private function deleteEach(callable $addConditions, callable $onDeleted): int {
		$count = 0;
		$lastId = 0;

		do {
			$select = $this->db->getQueryBuilder();
			$select->select('id', 'owner', 'title')
				->from($this->getTableName())
				->where($select->expr()->gt('id', $select->createNamedParameter($lastId, IQueryBuilder::PARAM_INT)))
				->orderBy('id')
				->setMaxResults(self::DELETE_CHUNK_SIZE);
			$addConditions($select);
			$result = $select->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			foreach ($rows as $row) {
				$lastId = (int)$row['id'];
				$delete = $this->db->getQueryBuilder();
				$delete->delete($this->getTableName())
					->where($delete->expr()->eq('id', $delete->createNamedParameter($lastId, IQueryBuilder::PARAM_INT)));
				// check again, the poll could have been restored or transferred meanwhile
				$addConditions($delete);
				if ($delete->executeStatement() > 0) {
					$count++;
					$onDeleted($lastId, (string)$row['owner'], (string)$row['title']);
				}
			}
		} while (count($rows) === self::DELETE_CHUNK_SIZE);

		return $count;
	}

	/**
	 * Build the enhanced query with joined tables
	 */
	protected function buildQuery(bool $detailed = true): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();

		$qb->select(self::TABLE . '.*')
			->from($this->getTableName(), self::TABLE)
			->groupBy(self::TABLE . '.id');

		$currentUserId = $this->userSession->getCurrentUserId();
		$currentUserParam = $qb->createNamedParameter($currentUserId, IQueryBuilder::PARAM_STR);
		$pollGroupsAlias = 'poll_groups';

		$this->subQueryMaxDate($qb, self::TABLE);

		$this->joinUserRole($qb, self::TABLE, $currentUserParam);
		$this->joinGroupShares($qb, self::TABLE);
		$this->joinPollGroups($qb, self::TABLE, $pollGroupsAlias);
		$this->joinPollGroupShares($qb, $pollGroupsAlias, $currentUserParam, $pollGroupsAlias);
		$this->subQueryParticipantsCount($qb, self::TABLE);

		$this->subQueryVotesCount($qb, self::TABLE, $currentUserParam);

		if ($detailed) {
			// Is not relevant for the polls collection
			$this->subQueryVotesCount($qb, self::TABLE, $currentUserParam, Vote::VOTE_YES);
			$this->subQueryVotesCount($qb, self::TABLE, $currentUserParam, Vote::VOTE_NO);
			$this->subQueryVotesCount($qb, self::TABLE, $currentUserParam, Vote::VOTE_EVENTUALLY);
			$this->subQueryOrphanedVotesCount($qb, self::TABLE, $currentUserParam);
		}

		return $qb;
	}

	/**
	 * Joins shares to evaluate user role
	 *
	 * @param IQueryBuilder $qb the query builder to add the join to
	 * @param string $fromAlias the alias of the main poll table
	 * @param IParameter $currentUserParam the current user parameter to filter shares by user
	 * @param string $joinAlias the alias for the join, defaults to 'user_shares'
	 */
	protected function joinUserRole(
		IQueryBuilder &$qb,
		string $fromAlias,
		IParameter $currentUserParam,
		string $joinAlias = 'user_shares',
	): void {
		$emptyString = $qb->expr()->literal('');

		$qb->addSelect($qb->createFunction('coalesce(' . $joinAlias . '.type, ' . $emptyString . ') AS user_role'))
			->addGroupBy($joinAlias . '.type');

		$qb->selectAlias($joinAlias . '.locked', 'is_current_user_locked')
			->addGroupBy($joinAlias . '.locked');

		$qb->addSelect($qb->createFunction('coalesce(' . $joinAlias . '.token, ' . $emptyString . ') AS share_token'))
			->addGroupBy($joinAlias . '.token');

		$qb->leftJoin(
			$fromAlias,
			Share::TABLE,
			$joinAlias,
			$qb->expr()->andX(
				$qb->expr()->eq($joinAlias . '.poll_id', $fromAlias . '.id'),
				$qb->expr()->eq($joinAlias . '.user_id', $currentUserParam),
				$qb->expr()->notIn($joinAlias . '.type', $qb->createNamedParameter(Share::COLLECTIVE_TYPES, IQueryBuilder::PARAM_STR_ARRAY)),
				$qb->expr()->eq($joinAlias . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)),
			)
		);
	}

	/**
	 * Join group shares of this poll
	 *
	 * @param IQueryBuilder $qb the query builder to add the join to
	 * @param string $fromAlias the alias of the main poll table
	 * @param string $joinAlias the alias for the join, defaults to 'group_shares'
	 */
	protected function joinGroupShares(
		IQueryBuilder &$qb,
		string $fromAlias,
		string $joinAlias = 'group_shares',
	): void {

		SqlHelper::getConcatenatedArray(
			qb: $qb,
			concatColumn: $joinAlias . '.user_id',
			asColumn: 'group_shares',
			dbProvider: $this->db->getDatabaseProvider(),
		);

		$qb->leftJoin(
			$fromAlias,
			Share::TABLE,
			$joinAlias,
			$qb->expr()->andX(
				$qb->expr()->eq($joinAlias . '.poll_id', $fromAlias . '.id'),
				$qb->expr()->eq($joinAlias . '.type', $qb->expr()->literal(Share::TYPE_GROUP)),
				$qb->expr()->eq($joinAlias . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)),
			)
		);
	}

	/**
	 * Joins poll groups, the poll belongs to
	 *
	 * @param IQueryBuilder $qb the query builder to add the join to
	 * @param string $fromAlias the alias of the main poll table
	 * @param string $joinAlias the alias for the join, defaults to 'poll_groups'
	 */
	protected function joinPollGroups(
		IQueryBuilder $qb,
		string $fromAlias,
		string $joinAlias = 'poll_groups',
	): void {

		SqlHelper::getConcatenatedArray(
			qb: $qb,
			concatColumn: $joinAlias . '.group_id',
			asColumn: 'poll_groups',
			dbProvider: $this->db->getDatabaseProvider(),
		);

		$qb->leftJoin(
			$fromAlias,
			PollGroup::RELATION_TABLE,
			$joinAlias,
			$qb->expr()->andX(
				$qb->expr()->eq(self::TABLE . '.id', $joinAlias . '.poll_id'),
			)
		);
	}

	/**
	 * Joins shares that are set for poll groups
	 * Poll group shares are meant to inherit access
	 * Higher access types will win. Currently poll groups are only availablke for
	 * authenticated users.
	 *
	 * Supported share types are User and Admin
	 * Groups, Teams will not work atm.
	 *
	 * @param IQueryBuilder $qb the query builder to add the join to
	 * @param string $fromAlias the alias of the main poll table
	 * @param IParameter $currentUserParam the current user parameter to filter shares by user
	 * @param string $pollGroupsAlias the alias of the poll groups table
	 * @param string $joinAlias the alias for the join, defaults to 'poll_group_shares'
	 */
	protected function joinPollGroupShares(
		IQueryBuilder $qb,
		string $fromAlias,
		IParameter $currentUserParam,
		string $pollGroupsAlias,
		string $joinAlias = 'poll_group_shares',
	): void {

		SqlHelper::getConcatenatedArray(
			qb: $qb,
			concatColumn: $joinAlias . '.type',
			asColumn: 'poll_group_user_shares',
			dbProvider: $this->db->getDatabaseProvider(),
		);

		$qb->leftJoin(
			$fromAlias,
			Share::TABLE,
			$joinAlias,
			$qb->expr()->andX(
				$qb->expr()->eq($joinAlias . '.group_id', $pollGroupsAlias . '.group_id'),
				$qb->expr()->eq($joinAlias . '.deleted', $qb->expr()->literal(0, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq($joinAlias . '.user_id', $currentUserParam),
			)
		);
	}

	/**
	 * SubQuery the max option date for date polls
	 * the max value is null
	 * and adds the number of available options
	 *
	 * @param IQueryBuilder $qb the query builder to add the subquery to
	 * @param string $fromAlias the alias of the main poll table
	 */
	protected function subQueryMaxDate(
		IQueryBuilder &$qb,
		string $fromAlias,
	): void {
		$subQuery = $this->db->getQueryBuilder();

		$subQuery->select($subQuery->func()->max('options.timestamp'))
			->from(Option::TABLE, 'options')
			->where($subQuery->expr()->eq('options.poll_id', $fromAlias . '.id'))
			->andWhere($subQuery->expr()->eq('options.deleted', $subQuery->expr()->literal(0, IQueryBuilder::PARAM_INT)));

		$qb->selectAlias($qb->createFunction('(' . $subQuery->getSQL() . ')'), 'max_date');
	}

	/**
	 * SubQuery the user vote stats
	 * Adds the current user votes, yes, no, maybe and orphaned votes
	 * The result will be added to the main query as a subquery
	 *  - total count results in `current_user_votes`, if $answerFilter is null
	 *  - {$answerFilter} count results in `current_user_votes_{$answerFilter}`
	 *
	 * @param IQueryBuilder $qb the query builder to add the subquery to
	 * @param string $fromAlias the alias of the main poll table
	 * @param IParameter $currentUserParam the current user parameter to filter votes by user
	 * @param string|null $answerFilter the answer filter to apply, can be 'yes', 'no', 'maybe' or null for total votes
	 */
	protected function subQueryVotesCount(
		IQueryBuilder &$qb,
		string $fromAlias,
		IParameter $currentUserParam,
		?string $answerFilter = null,
	): void {
		$subAlias = 'votes';
		$alias = 'current_user_votes';

		$subQuery = $this->db->getQueryBuilder();
		$expr = $subQuery->expr();

		$subQuery->select($subQuery->func()->count($subAlias . '.id'))
			->from(Vote::TABLE, $subAlias)
			->where($expr->eq($subAlias . '.poll_id', $fromAlias . '.id'))
			->andWhere($expr->eq($subAlias . '.user_id', $currentUserParam));

		// filter by answer
		if ($answerFilter !== null && $answerFilter !== '') {
			$subQuery->andWhere($expr->eq($subAlias . '.vote_answer', $qb->createNamedParameter($answerFilter, IQueryBuilder::PARAM_STR)));
			$alias = $alias . '_' . $answerFilter;
		}

		$qb->selectAlias($qb->createFunction('(' . $subQuery->getSQL() . ')'), $alias);
	}

	/**
	 * SubQuery the count of orphaned votes
	 * Orphaned votes are votes that do not have a matching option in the poll
	 * This is used to detect if a user has voted for an option that has been deleted
	 * and therefore the vote is orphaned.
	 *
	 * @param IQueryBuilder $qb the query builder to add the subquery to
	 * @param string $fromAlias the alias of the main poll table
	 * @param IParameter $currentUserParam the current user parameter to filter votes by user
	 */
	protected function subQueryOrphanedVotesCount(
		IQueryBuilder &$qb,
		string $fromAlias,
		IParameter $currentUserParam,
	): void {
		$subAlias = 'v';
		$optionAlias = 'o';
		$alias = 'current_user_orphaned_votes';

		$subQuery = $this->db->getQueryBuilder();
		$expr = $subQuery->expr();

		$subQuery->select($subQuery->func()->count($subAlias . '.id'))
			->from(Vote::TABLE, $subAlias)
			->leftJoin(
				$subAlias,
				Option::TABLE,
				$optionAlias,
				$expr->andX(
					$expr->eq($optionAlias . '.poll_id', $subAlias . '.poll_id'),
					$expr->eq($optionAlias . '.poll_option_hash', $subAlias . '.vote_option_hash'),
					$expr->eq($optionAlias . '.deleted', $expr->literal(0, IQueryBuilder::PARAM_INT))
				)
			)
			->where($expr->eq($subAlias . '.poll_id', $fromAlias . '.id'))
			->andWhere($expr->eq($subAlias . '.user_id', $currentUserParam))
			->andWhere($expr->isNull($optionAlias . '.id')); // orphaned!

		$qb->selectAlias($qb->createFunction('(' . $subQuery->getSQL() . ')'), $alias);
	}

	/**
	 * SubQuery the count of participants in poll
	 *
	 * This is a subquery and not a join, because joined votes would multiply
	 * the rows of the shares and the poll groups
	 *
	 * @param IQueryBuilder $qb the query builder to add the subquery to
	 * @param string $fromAlias the alias of the main poll table
	 */
	protected function subQueryParticipantsCount(
		IQueryBuilder &$qb,
		string $fromAlias,
	): void {
		$subAlias = 'participants';

		$subQuery = $this->db->getQueryBuilder();

		$subQuery->select($subQuery->createFunction('COUNT(DISTINCT(' . $subAlias . '.user_id))'))
			->from(Vote::TABLE, $subAlias)
			->where($subQuery->expr()->eq($subAlias . '.poll_id', $fromAlias . '.id'));

		$qb->selectAlias($qb->createFunction('(' . $subQuery->getSQL() . ')'), 'participants_count');
	}

	/**
	 * Expression to preselect all polls, the given user could have access to
	 *
	 * This only limits the number of loaded polls and does not replace the permission check
	 * of Poll::PERMISSION_POLL_ACCESS. Every way to get access to a poll in
	 * Poll::getAllowAccessPoll() has to be covered here, otherwise polls are missing.
	 *
	 * @param IQueryBuilder $qb the query builder to add the parameters to
	 * @param string $userId the user to find polls for
	 * @param string[] $groupIds ids of all groups the user is member of
	 * @param int $sharePollId id of the poll the user accessed via a share token, 0 if none
	 */
	protected function getAccessCandidates(IQueryBuilder $qb, string $userId, array $groupIds, int $sharePollId): ICompositeExpression {
		$expr = $qb->expr();
		$pollIdColumn = self::TABLE . '.id';
		$userParam = $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR);
		$notDeleted = $expr->literal(0, IQueryBuilder::PARAM_INT);

		// The user participated in the poll
		$voted = $this->db->getQueryBuilder();
		$voted->select('own_votes.poll_id')
			->from(Vote::TABLE, 'own_votes')
			->where($expr->eq('own_votes.user_id', $userParam));

		// The poll is shared with the user or one of the user's groups
		$sharees = $expr->eq('own_shares.user_id', $userParam);
		if ($groupIds) {
			$sharees = $expr->orX(
				$sharees,
				$expr->andX(
					$expr->eq('own_shares.type', $expr->literal(Share::TYPE_GROUP)),
					$expr->in('own_shares.user_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)),
				),
			);
		}
		$shared = $this->db->getQueryBuilder();
		$shared->select('own_shares.poll_id')
			->from(Share::TABLE, 'own_shares')
			->where($sharees)
			->andWhere($expr->eq('own_shares.deleted', $notDeleted));

		// The poll belongs to a poll group, which is shared with the user
		$sharedByPollGroup = $this->db->getQueryBuilder();
		$sharedByPollGroup->select('group_relation.poll_id')
			->from(PollGroup::RELATION_TABLE, 'group_relation')
			->innerJoin(
				'group_relation',
				Share::TABLE,
				'own_group_shares',
				$expr->eq('own_group_shares.group_id', 'group_relation.group_id'),
			)
			->where($expr->eq('own_group_shares.user_id', $userParam))
			->andWhere($expr->eq('own_group_shares.deleted', $notDeleted));

		return $expr->orX(
			$expr->eq(self::TABLE . '.owner', $userParam),
			$expr->eq(self::TABLE . '.access', $expr->literal(Poll::ACCESS_OPEN)),
			$expr->eq($pollIdColumn, $qb->createNamedParameter($sharePollId, IQueryBuilder::PARAM_INT)),
			$expr->in($pollIdColumn, $qb->createFunction($voted->getSQL())),
			$expr->in($pollIdColumn, $qb->createFunction($shared->getSQL())),
			$expr->in($pollIdColumn, $qb->createFunction($sharedByPollGroup->getSQL())),
		);
	}
}
