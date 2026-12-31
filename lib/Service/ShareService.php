<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Service;

use OCA\Polls\Db\CommentMapper;
use OCA\Polls\Db\OptionMapper;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\PollGroup;
use OCA\Polls\Db\PollGroupMapper;
use OCA\Polls\Db\PollMapper;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Db\VoteMapper;
use OCA\Polls\Event\ShareAutoCreateEvent;
use OCA\Polls\Event\ShareChangedDisplayNameEvent;
use OCA\Polls\Event\ShareChangedEmailEvent;
use OCA\Polls\Event\ShareChangedLabelEvent;
use OCA\Polls\Event\ShareChangedRegistrationConstraintEvent;
use OCA\Polls\Event\ShareCreateEvent;
use OCA\Polls\Event\ShareDeletedEvent;
use OCA\Polls\Event\ShareLockedEvent;
use OCA\Polls\Event\ShareRegistrationEvent;
use OCA\Polls\Event\ShareTypeChangedEvent;
use OCA\Polls\Exceptions\ForbiddenException;
use OCA\Polls\Exceptions\InvalidEmailAddress;
use OCA\Polls\Exceptions\InvalidShareTypeException;
use OCA\Polls\Exceptions\InvalidUsernameException;
use OCA\Polls\Exceptions\NotFoundException;
use OCA\Polls\Exceptions\ShareAlreadyExistsException;
use OCA\Polls\Exceptions\ShareNotFoundException;
use OCA\Polls\Model\SentResult;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Model\UserBase;
use OCA\Polls\UserSession;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

class ShareService {
	/** @var Share[] * */
	private array $shares;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private LoggerInterface $logger,
		private IEventDispatcher $eventDispatcher,
		private ISecureRandom $secureRandom,
		private ShareMapper $shareMapper,
		private SystemService $systemService,
		private Share $share,
		private MailService $mailService,
		private AppSettings $appSettings,
		private NotificationService $notificationService,
		private PollMapper $pollMapper,
		private UserMapper $userMapper,
		private UserSession $userSession,
		private VoteMapper $voteMapper,
		private OptionMapper $optionMapper,
		private CommentMapper $commentMapper,
		private PollGroupMapper $pollGroupMapper,
	) {
		$this->shares = [];
	}

	/**
	 * Read all shares of a poll based on the poll id and return list as array
	 *
	 * @return Share[]
	 *
	 * @psalm-return array<array-key, Share>
	 */
	public function list(int $pollOrPollGroupId, string $purpose = 'poll'): array {
		try {
			if ($purpose === 'poll') {
				$poll = $this->pollMapper->get($pollOrPollGroupId)
					->request(Poll::PERMISSION_POLL_EDIT);
				$this->shares = $this->shareMapper->findByPoll($pollOrPollGroupId, $poll->getPollGroups());
			} else {
				$this->pollGroupMapper->find($pollOrPollGroupId)
					->request(PollGroup::PERMISSION_POLL_GROUP_EDIT);
				$this->shares = $this->shareMapper->findByPollGroup($pollOrPollGroupId);
			}
		} catch (ForbiddenException $e) {
			return [];
		} catch (DoesNotExistException $e) {
			return [];
		}
		$this->sortByCategory();
		return $this->shares;
	}

	/**
	 * Read all univited shares of a poll based on the poll id and return list as array
	 *
	 * @return Share[]
	 *
	 * @psalm-return array<array-key, Share>
	 */
	public function listNotInvited(int $pollId): array {
		try {
			$this->pollMapper->get($pollId)
				->request(Poll::PERMISSION_POLL_EDIT);
			$this->shares = $this->shareMapper->findByPollNotInvited($pollId);
		} catch (ForbiddenException $e) {
			return [];
		} catch (DoesNotExistException $e) {
			return [];
		}
		$this->sortByCategory();
		return $this->shares;
	}

	/**
	 * Request access to a share by share token
	 * Returns the share for the given token, if the user has access to it.
	 * - If the user accesses a public share and is logged in, a personal share
	 *   will be created for the user and returned instead of the public share.
	 * - In case of convertable shares (email and contact shares), the share
	 *   will be converted to an external share with a unique user id
	 *
	 * @param string $token Token of share to get
	 */
	public function getEffectiveShare(?string $token = null): Share {
		$this->share = $token !== null
			? $this->shareMapper->findByToken($token)
			: $this->userSession->getShare();

		$this->validateShareType();

		$poll = $this->pollMapper->get($this->share->getPollIdOrFail());

		// TODO: remove after label migration is complete
		if ($this->share->getType() === Share::TYPE_PUBLIC) {
			$this->share->setDisplayName('');
		}

		$effectiveShare = match (true) {
			// User is already involved: return their personal share or the accessed share
			$poll->getIsInvolved()
				=> $poll->getShareToken()
					? $this->shareMapper->findByToken($poll->getShareToken())
					: $this->share,

			// Logged-in user on public share: create/retrieve personal share
			$this->share->getType() === Share::TYPE_PUBLIC && $this->userSession->getIsLoggedIn()
				=> $this->registerInternalUser($this->share->getToken()),

			// Email/contact share: convert to external share
			in_array($this->share->getType(), Share::CONVERATABLE_PUBLIC_SHARES, true)
				=> $this->convertPersonalPublicShareToExternalShare(),

			// Default: return validated share as-is
			default => $this->share,
		};

		if ($effectiveShare->getType() === Share::TYPE_EXTERNAL) {
			$needsUpdate = false;

			// TODO: Remove UTC check after migration period — patches shares incorrectly saved with UTC default
			if (!$effectiveShare->getTimeZoneName() || $effectiveShare->getTimeZoneName() === 'UTC') {
				$clientTz = $this->userSession->getClientTimeZoneName();
				if ($clientTz) {
					$effectiveShare->setTimeZoneName($clientTz);
					$needsUpdate = true;
				}
			}

			if (!$effectiveShare->getLanguage()) {
				$clientLang = $this->userSession->getClientLanguageName();
				if ($clientLang) {
					$effectiveShare->setLanguage($clientLang);
					$needsUpdate = true;
				}
			}

			if ($needsUpdate) {
				$this->shareMapper->update($effectiveShare);
			}
		}

		return $effectiveShare;
	}

	/**
	 * Get share by token without access check
	 *
	 * @param string $token Token of share to get
	 */
	public function get(string $token): Share {
		return $this->share = $this->shareMapper->findByToken($token);
	}

	/**
	 * Change share type
	 */
	public function setType(string $token, string $type): Share {
		$this->share = $this->shareMapper->findByToken($token);
		$this->pollMapper->get($this->share->getPollIdOrFail())
			->request(Poll::PERMISSION_POLL_EDIT);

		if ($type === Share::TYPE_ADMIN && $this->share->getLocked()) {
			// Locked users must be unlocked first
			return $this->share;
		}

		// ATM only type user can transform to type admin and vice versa
		if (($type === Share::TYPE_ADMIN && $this->share->getType() === Share::TYPE_USER)
		 || ($type === Share::TYPE_USER && $this->share->getType() === Share::TYPE_ADMIN)) {
			$this->share->setType($type);
			$this->share = $this->shareMapper->update($this->share);
			$this->eventDispatcher->dispatchTyped(new ShareTypeChangedEvent($this->share));
		}

		return $this->share;
	}

	/**
	 * Set email requirement for public poll registration
	 * @param string $token Token of share to update
	 * @param string $value One of the Share::EMAIL_* constants
	 * @return Share
	 * @throws NotFoundException if token does not exist
	 * @throws ForbiddenException if user has no permission to edit the poll
	 * @throws ShareNotFoundException if token does not exist in shareMapper
	 */
	public function setPublicPollEmail(string $token, string $value): Share {
		try {
			$this->share = $this->shareMapper->findByToken($token);
			$this->pollMapper->get($this->share->getPollIdOrFail())
				->request(Poll::PERMISSION_POLL_EDIT);
			$this->share->setPublicPollEmail($value);
			$this->share = $this->shareMapper->update($this->share);
		} catch (ShareNotFoundException $e) {
			throw new NotFoundException('Token ' . $token . ' does not exist');
		}
		$this->eventDispatcher->dispatchTyped(new ShareChangedRegistrationConstraintEvent($this->share));

		return $this->share;
	}

	/**
	 * Set emailAddress of personal public share
	 *
	 * @param Share $share Share to update
	 * @param string $emailAddress new email address to set
	 * @param bool $emptyIsValid Set true, if empty email address should be accepted, otherwise an exception will be thrown
	 * @throws InvalidShareTypeException if share type is not external
	 * @throws InvalidEmailAddress if email address is not valid
	 *
	 *
	 * @return Share
	 */
	public function setEmailAddress(Share $share, string $emailAddress, bool $emptyIsValid = false): Share {
		if ($share->getType() === Share::TYPE_EXTERNAL) {
			MailService::validateEmailAddress($emailAddress, $emptyIsValid);
			$share->setEmailAddress($emailAddress);
			// TODO: Send confirmation
			$share = $this->shareMapper->update($share);
		} else {
			throw new InvalidShareTypeException('Email address can only be set in external shares.');
		}

		$this->eventDispatcher->dispatchTyped(new ShareChangedEmailEvent($share));

		return $share;
	}

	/**
	 * Send the personal link to an external participant
	 *
	 * @param string $emailAddress Send the link to this address. It is stored in the share, unless the owner
	 *                             chose not to ask for email addresses. Empty: use the stored address
	 * @throws InvalidShareTypeException if share type is not external
	 * @throws InvalidEmailAddress if email address is not valid
	 */
	public function sendPersonalLink(Share $share, string $emailAddress = ''): SentResult {
		if ($share->getType() !== Share::TYPE_EXTERNAL) {
			throw new InvalidShareTypeException('The personal link can only be sent for external shares.');
		}

		MailService::validateEmailAddress($emailAddress, true);

		if ($emailAddress !== ''
			&& $emailAddress !== $share->getEmailAddress()
			&& $share->getPublicPollEmail() !== Share::EMAIL_DISABLED
		) {
			$this->setEmailAddress($share, $emailAddress);
		}

		return $this->mailService->sendPersonalLink($share, $emailAddress);
	}

	/**
	 * Set displayName of personal share
	 *
	 * @return Share
	 */
	public function setDisplayName(string $displayName, string $token): Share {
		$this->share = $this->shareMapper->findByToken($token);

		if ($this->share->getType() === Share::TYPE_EXTERNAL) {
			$displayName = $this->systemService->validatePublicUsername($displayName, share: $this->share);
			$this->share->setDisplayName($displayName);
			$dispatchEvent = new ShareChangedDisplayNameEvent($this->share);

		} else {
			throw new InvalidShareTypeException('Displayname can only be set for external shares.');
		}

		$this->share = $this->shareMapper->update($this->share);
		$this->eventDispatcher->dispatchTyped($dispatchEvent);

		return $this->share;
	}

	/**
	 * Set label of public share
	 *
	 * @return Share
	 */
	public function setLabel(string $label, string $token): Share {
		$this->share = $this->shareMapper->findByToken($token);

		if ($this->share->getType() === Share::TYPE_PUBLIC) {
			$this->pollMapper->get($this->share->getPollIdOrFail())
				->request(Poll::PERMISSION_POLL_EDIT);
			$this->share->setLabel($label);

			$dispatchEvent = new ShareChangedLabelEvent($this->share);
		} else {
			throw new InvalidShareTypeException('Label can only be set for public shares.');
		}

		$this->share = $this->shareMapper->update($this->share);
		$this->eventDispatcher->dispatchTyped($dispatchEvent);

		return $this->share;
	}

	/**
	 * Delete email address of the personal share
	 */
	public function deleteEmailAddress(Share $share): Share {
		if ($share->getType() === Share::TYPE_EXTERNAL) {
			$share->setEmailAddress('');
			return $this->shareMapper->update($share);
		} else {
			throw new InvalidShareTypeException('Email address can only be removed from external shares.');
		}
	}

	/**
	 * Convert convertable public shares to external share and generates a unique user id
	 * @param string|null $userId
	 * @param string|null $displayName
	 * @param string|null $emailAddress
	 * @param string|null $timeZone
	 * @param string|null $language
	 */
	private function convertPersonalPublicShareToExternalShare(
		?string $userId = null,
		?string $displayName = null,
		?string $emailAddress = null,
		?string $timeZone = null,
		?string $language = null,
	): Share {

		// paranoia double check
		if (!in_array($this->share->getType(), Share::CONVERATABLE_PUBLIC_SHARES, true)) {
			throw new InvalidShareTypeException('Cannot convert share type ' . $this->share->getType() . ' to external share');
		}

		$initialUserId = $this->share->getUserId();
		$this->share->setUserId($userId ?? $this->generatePublicUserId());
		$this->share->setDisplayName($displayName ?? $this->share->getDisplayName());
		$this->share->setTimeZoneName($timeZone ?? $this->share->getTimeZoneName());
		$this->share->setLanguage($language ?? $this->share->getLanguage());

		if ($emailAddress !== null && $emailAddress !== '' && $emailAddress !== $this->share->getEmailAddress()) {
			// reset invitation sent, if email address is changed
			$this->share->setInvitationSent(0);
		}
		$this->share->setEmailAddress($emailAddress ?? $this->share->getEmailAddress());

		// convert to type external
		$this->share->setType(Share::TYPE_EXTERNAL);

		// remove personal information from user id
		$this->share->setUserId($this->generatePublicUserId());
		$this->share = $this->shareMapper->update($this->share);
		$this->convertDependingObjects($initialUserId, $this->share->getUserId(), $this->share->getPollIdOrFail());
		return $this->share;
	}

	/**
	 * Rename userId as a follow up on renaming share's userId
	 * This methods covers the situation, where a userId of a share
	 * is changed, but there are already existing votes or options
	 * belonging to the renamed user
	 *
	 * This situation could occur, if a user already registered before the update to 7.2.4 and
	 * already voted, commented or suggested an option and reenters the poll with an email or contact share
	 *
	 * added in Polls 7.2.4 (can be removed later)
	 */
	private function convertDependingObjects(string $userId, string $replacementId, int $pollId): void {
		$this->voteMapper->renameUserId($userId, $replacementId, $pollId);
		$this->optionMapper->renameUserId($userId, $replacementId, $pollId);
		$this->commentMapper->renameUserId($userId, $replacementId, $pollId);
	}

	/**
	 * Delete or restore share by Token
	 * @param string $token Share of token to delete
	 * @param bool $restore Set true, if share is to be restored
	 */
	public function deleteByToken(string $token, bool $restore = false): Share {
		$share = $this->shareMapper->findByToken($token, true);
		return $this->delete($share, $restore);
	}

	/**
	 * Delete or restore share
	 * @param Share $share Share to delete or restore
	 * @param bool $restore Set true, if share is to be restored
	 */
	public function delete(Share $share, bool $restore = false): Share {
		$pollId = $share->getPollId();
		$groupId = $share->getGroupId();
		if (!$pollId && $groupId) {
			$this->pollGroupMapper->find($groupId)
				->request(PollGroup::PERMISSION_POLL_GROUP_EDIT);
		} elseif ($pollId && !$groupId) {
			$this->pollMapper->get($pollId)
				->request(Poll::PERMISSION_POLL_EDIT);
		}

		$share->setDeleted($restore ? 0 : time());
		$this->shareMapper->update($share);

		// skip event when deleting a poll group share
		if ($pollId) {
			$this->eventDispatcher->dispatchTyped(new ShareDeletedEvent($share));
		}
		return $share;
	}

	/**
	 * Lock or unlock share
	 * @param string $token Share of token to lock/unlock
	 * @param bool $unlock Set true, if share is to be unlocked
	 */
	public function lockByToken(string $token, bool $unlock = false): Share {
		$share = $this->shareMapper->findByToken($token, getDeleted: true);
		return $this->lock($share, unlock: $unlock);
	}

	/**
	 * Lock or unlock share
	 * Poll admins lose their admin rights permanently. This is done for unlocking as well,
	 * because shares locked by former versions are still stored as admin.
	 * @param Share $share Share to lock/unlock
	 * @param bool $unlock Set true, if share is to be unlocked
	 */
	private function lock(Share $share, bool $unlock = false): Share {
		$this->pollMapper->get($share->getPollIdOrFail())
			->request(Poll::PERMISSION_POLL_EDIT);

		$isAdminShare = $share->getStoredType() === Share::TYPE_ADMIN;
		if ($isAdminShare) {
			$share->setType(Share::TYPE_USER);
		}

		$share->setLocked($unlock ? 0 : time());
		$this->shareMapper->update($share);

		if ($isAdminShare) {
			$this->eventDispatcher->dispatchTyped(new ShareTypeChangedEvent($share));
		}
		$this->eventDispatcher->dispatchTyped(new ShareLockedEvent($share));

		return $share;
	}

	public function sendAllInvitations(int $pollId): SentResult {
		$sentResult = new SentResult();
		$shares = $this->listNotInvited($pollId);

		// first resolve group shares
		foreach ($shares as $share) {
			if (in_array($share->getType(), Share::RESOLVABLE_SHARES)) {
				$this->resolveGroup($share);
			}
		}

		// finally send invitation for all not already invited sharees
		// Who has already voted, knows about the poll
		$shares = $this->listNotInvited($pollId);
		foreach ($shares as $share) {
			if (!in_array($share->getType(), Share::RESOLVABLE_SHARES) && !$share->getHasVoted()) {
				$this->sendInvitation($share, $sentResult);
			}
		}
		return $sentResult;
	}

	/**
	 * Resolve a group share into it's member shares and and replace the group share
	 * @param string $token Token of share to lock/unlock
	 */
	public function resolveGroupByToken(string $token): array {
		$share = $this->get($token);
		return $this->resolveGroup($share);
	}

	/**
	 * Resolve a group share into it's member shares and and replace the group share
	 * @param Share $share Share to lock/unlock
	 */
	private function resolveGroup(Share $share): array {
		$shares = [];
		if (!in_array($share->getType(), Share::RESOLVABLE_SHARES)) {
			throw new InvalidShareTypeException('Cannot resolve members from share type ' . $share->getType());
		}

		foreach (UserMapper::createUserObject($share->getType(), $share->getUserId())->getMembers() as $member) {
			try {
				$newShare = $this->createShare($share->getPollIdOrFail(), $member);
				$shares[] = $newShare;
			} catch (ForbiddenException $e) {
				// skip, if user is not allowed to add share, usually because of forbidden share type
				// skip share creation silenly
				continue;
			} catch (ShareAlreadyExistsException $e) {
				continue;
			}
		}

		$this->delete($share);
		return $shares;
	}

	/**
	 * Sent invitation mails for a share
	 * Additionally send notification via notifications
	 * @param Share $share
	 * @param SentResult $sentResult to collect results
	 */
	public function sendInvitation(Share $share, SentResult &$sentResult = new SentResult()): SentResult {
		if (in_array($share->getType(), [Share::TYPE_USER, Share::TYPE_ADMIN], true)) {
			$this->notificationService->sendInvitation($share->getPollIdOrFail(), $share->getUserId());
		} elseif ($share->getType() === Share::TYPE_GROUP) {
			foreach ($share->resolveUser()->getMembers() as $member) {
				$this->notificationService->sendInvitation($share->getPollIdOrFail(), $member->getId());
			}
		}

		return $this->mailService->sendInvitation($share, $sentResult);
	}

	private function generatePublicUserId(string $prefix = 'ex_'): string {
		$publicUserId = '';

		while ($publicUserId === '') {
			$publicUserId = $prefix . $this->secureRandom->generate(
				8,
				ISecureRandom::CHAR_DIGITS
					. ISecureRandom::CHAR_LOWER
					. ISecureRandom::CHAR_UPPER
			);

			try {
				// make sure, the user id is unique
				$publicUserId = $this->systemService->validatePublicUsername($publicUserId, share: $this->share);
			} catch (InvalidUsernameException $e) {
				$publicUserId = '';
			}
		}
		return $publicUserId;
	}

	/**
	 * Use case 1a: Owner creates a public share link for a poll
	 */
	public function createPublicShare(int $pollId): Share {
		$this->pollMapper->get($pollId)
			->request(Poll::PERMISSION_POLL_EDIT)
			->request(Poll::PERMISSION_SHARE_ADD)
			->request(Poll::PERMISSION_SHARE_ADD_EXTERNAL);
		$this->appSettings->getPublicSharesAllowed();

		$shareUser = UserMapper::createUserObject(UserBase::TYPE_PUBLIC, '');

		try {
			$share = $this->createNewShare($pollId, $shareUser);
			$this->eventDispatcher->dispatchTyped(new ShareCreateEvent($share));
		} catch (ShareAlreadyExistsException $e) {
			// nothing changed, so no event is needed
			$share = $e->getShare();
		}

		return $share;
	}

	/**
	 * Use case 1b: Owner shares poll with a specific user object (User, Group, Team, Contact, External)
	 * Contacts are automatically converted to external shares (with email) in Share::setFromUserObject()
	 */
	public function createShare(int $pollOrPollGroupId, UserBase $userGroup, string $purpose = 'poll'): Share {
		if ($purpose === 'poll') {
			$poll = $this->pollMapper->get($pollOrPollGroupId)
				->request(Poll::PERMISSION_POLL_EDIT)
				->request(Poll::PERMISSION_SHARE_ADD);

			if (in_array($userGroup->getType(), [
				UserBase::TYPE_GHOST,
				UserBase::TYPE_CONTACT,
				UserBase::TYPE_CONTACTGROUP,
				UserBase::TYPE_EMAIL,
				UserBase::TYPE_EXTERNAL,
			], true)) {
				$poll->request(Poll::PERMISSION_SHARE_ADD_EXTERNAL);
			}
			$preventInvitation = false;
		} else {
			try {
				$this->pollGroupMapper->find($pollOrPollGroupId)
					->request(PollGroup::PERMISSION_POLL_GROUP_EDIT);
			} catch (DoesNotExistException $e) {
				throw new NotFoundException('Poll group not found');
			}
			$preventInvitation = true;
		}

		try {
			$share = $this->createNewShare($pollOrPollGroupId, $userGroup, $preventInvitation, $purpose);
			if ($share->getPollId()) {
				$this->eventDispatcher->dispatchTyped(new ShareCreateEvent($share));
			}
		} catch (ShareAlreadyExistsException $e) {
			// nothing changed, so no event is needed
			$share = $e->getShare();
		}

		return $share;
	}

	/**
	 * Use case 2a: Guest user registers via a public share link
	 * Creates a new external share with displayName and optional email address
	 */
	public function registerGuest(
		string $token,
		string $displayName,
		string $emailAddress = '',
		string $timeZone = '',
	): Share {
		$this->share = $this->get($token);
		$publicShareId = $this->share->getId();

		if ($this->share->getType() !== Share::TYPE_PUBLIC) {
			throw new ForbiddenException('Registration is only allowed for public shares');
		}

		$displayName = $this->systemService->validatePublicUsername($displayName, share: $this->share);

		$publicPollEmail = $this->share->getPublicPollEmail();

		if ($publicPollEmail === Share::EMAIL_DISABLED) {
			$emailAddress = '';
		} else {
			MailService::validateEmailAddress($emailAddress, $publicPollEmail !== Share::EMAIL_MANDATORY);
		}

		$language = $this->systemService->getGenericLanguage();
		$userId = $this->generatePublicUserId();
		$user = UserMapper::createUserObject(Share::TYPE_EXTERNAL, $userId, $displayName, $emailAddress, $language, $language, $timeZone ?: $this->userSession->getClientTimeZone()->getName());

		$this->createNewShare(
			$this->share->getPollIdOrFail(),
			$user,
			$user->getEmailAddress() === '',
		);
		// The personal share has to know, whether an email address may be stored
		$this->share->setPublicPollEmail($publicPollEmail);
		$this->share = $this->shareMapper->update($this->share);
		$this->eventDispatcher->dispatchTyped(new ShareRegistrationEvent($this->share, $publicShareId));

		try {
			if (!$this->share->getInvitationSent()) {
				$this->mailService->sendRegistration($this->share);
			}
		} catch (\Exception $e) {
			$this->logger->error('Error sending Mail', ['emailAddress' => $this->share->getEmailAddress()]);
		}

		return $this->share;
	}

	/**
	 * Use case 2b: Logged-in NC user accesses poll via public share
	 * Automatically creates a personal user share if not already involved
	 */
	public function registerInternalUser(string $token): Share {
		$this->share = $this->get($token);
		$publicShareId = $this->share->getId();

		if ($this->share->getType() !== Share::TYPE_PUBLIC) {
			throw new ForbiddenException('Internal user registration is only allowed for public shares');
		}

		try {
			$this->share = $this->createNewShare(
				$this->share->getPollIdOrFail(),
				$this->userSession->getCurrentUser(),
				preventInvitation: true
			);
			$this->eventDispatcher->dispatchTyped(new ShareAutoCreateEvent($this->share, $publicShareId));
		} catch (ShareAlreadyExistsException) {
			$this->share = $this->shareMapper->findByPollAndUser(
				$this->share->getPollIdOrFail(),
				$this->userSession->getCurrentUserId()
			);
		}
		$this->userSession->setShareToken($this->share->getToken());
		return $this->share;
	}

	/**
	 * @deprecated Use createPublicShare(), createShare(), registerGuest(), or registerInternalUser() instead
	 */
	public function add(
		int $pollOrPollGroupId,
		string $type,
		string $userId = '',
		string $displayName = '',
		string $emailAddress = '',
		string $purpose = 'poll',
	): Share {
		if ($type === UserBase::TYPE_PUBLIC) {
			return $this->createPublicShare($pollOrPollGroupId);
		}
		$shareUser = $purpose === 'poll'
			? UserMapper::createUserObject($type, $userId, $displayName, $emailAddress)
			: $this->userMapper->getUserFromUserBase($userId);
		return $this->createShare($pollOrPollGroupId, $shareUser, $purpose);
	}

	private function sortByCategory(): void {
		$sortedShares = [];
		foreach (Share::TYPE_SORT_ARRAY as $shareType) {
			$filteredShares = array_filter($this->shares, function ($share) use ($shareType) {
				return $share->getType() === $shareType;
			});
			$sortedShares = array_merge($sortedShares, $filteredShares);
		}
		$this->shares = $sortedShares;
	}

	/**
	 * Validate if share type is allowed to be used to acess a poll
	 * and is accessible for use by the current user
	 */
	private function validateShareType(): void {

		$valid = match ($this->share->getType()) {
			// Public shares are always allowed
			Share::TYPE_PUBLIC => true,

			// External shares are only allowed, if the user is not logged in
			Share::TYPE_CONTACT, Share::TYPE_EMAIL, Share::TYPE_EXTERNAL
				=> !$this->userSession->getIsLoggedIn(),

			// User and Admin shares are only allowed, if the user is logged in and the share belongs to the current user
			Share::TYPE_USER, Share::TYPE_ADMIN
				=> $this->userSession->getIsLoggedIn() && $this->share->getUserId() === $this->userSession->getCurrentUserId(),

			// Note: $this->share->getUserId() is actually the group name in case of Share::TYPE_GROUP
			Share::TYPE_GROUP => $this->userSession->getIsLoggedIn() && $this->userSession->getCurrentUser()->getIsInGroup($this->share->getUserId()),

			default => throw new ForbiddenException("Invalid share type {$this->share->getType()}"),
		};

		if (!$valid) {
			throw new ForbiddenException("User is not allowed to use this share ({$this->share->getType()})");
		}
	}

	private function generateToken(): string {
		$token = null;
		$loopCounter = 0;
		while ($token === null) {
			$loopCounter++;
			$token = $this->secureRandom->generate(
				8,
				ISecureRandom::CHAR_DIGITS
				. ISecureRandom::CHAR_LOWER
				. ISecureRandom::CHAR_UPPER
			);
			try {
				$this->shareMapper->findByToken($token, true);
				// reset token, if it already exists
				$token = null;
			} catch (ShareNotFoundException) {
				$loopCounter = 0;
			}
			if ($loopCounter > 10) {
				// In case of uninspected situations, avoid an endless loop
				throw new \Exception('Unexpected loop count while trying to create a token for a new share');
			}
		}
		return $token;
	}
	/**
	 * create a new share
	 * Note: For poll groups only normal user shares are supported
	 * If pollId and pollGroupId are set, pollId is used to create a share for a poll and the poll group id is ignored.
	 *
	 * @param int $pollOrPollGroupId Poll or PollGroup id
	 * @param UserBase $userGroup UserBase object of the user group to share with
	 * @param bool $preventInvitation Set true, if no invitation should be sent
	 * @param string $purpose Purpose of the share, either 'poll' or 'pollGroup'
	 */
	private function createNewShare(
		int $pollOrPollGroupId,
		UserBase $userGroup,
		bool $preventInvitation = false,
		string $purpose = 'poll',
	): Share {
		$preventInvitation = $userGroup->getType() === UserBase::TYPE_PUBLIC ?: $preventInvitation;

		// Generate a unique id
		$token = $this->generateToken();

		$this->share = new Share();

		if ($purpose === 'poll') {
			$this->share->setPollId($pollOrPollGroupId);
			$this->share->setGroupId(0);
		} else {
			$this->share->setPollId(0);
			$this->share->setGroupId($pollOrPollGroupId);
		}

		$this->share->setToken($token);
		$this->share->setFromUserObject($userGroup, $token);
		$this->share->setInvitationSent($preventInvitation ? time() : 0);

		try {
			// The unique index does not detect persons, who already have a share of another type (i.e. admin)
			return $this->reuseExistingShare($this->shareMapper->findExisting($this->share));
		} catch (ShareNotFoundException $e) {
			// No share exists, create it
		}

		try {
			$this->share = $this->shareMapper->insert($this->share);
			// return new created share
			return $this->share;
		} catch (Exception $e) {
			// TODO: Change exception catch to actual exception
			// Currently OC\DB\Exceptions\DbalException is thrown instead of
			// UniqueConstraintViolationException
			// since the exception is from private namespace, we check the type string
			if (get_class($e) === 'OC\DB\Exceptions\DbalException' && $e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				// The share was added by a concurrent request
				return $this->reuseExistingShare($this->shareMapper->findExisting($this->share));
			}
			// other error
			throw $e;
		}
	}

	/**
	 * Restore the existing share, if it is deleted
	 *
	 * @throws ShareAlreadyExistsException if the share is not deleted
	 */
	private function reuseExistingShare(Share $share): Share {
		if (!$share->getDeleted()) {
			throw new ShareAlreadyExistsException($share);
		}

		$share->setDeleted(0);
		$share->setLocked(0);
		$share->setInvitationSent(0);
		$share->setToken($this->generateToken());
		if ($share->getType() === UserBase::TYPE_ADMIN) {
			$share->setType(UserBase::TYPE_USER);
		}
		// The share grants access again, so treat it as a new share
		$this->share = $this->shareMapper->update($share);
		return $this->share;
	}
}
