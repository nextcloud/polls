<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls;

use DateTimeZone;
use Exception;
use OCA\Polls\Db\Share;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Helper\Hash;
use OCA\Polls\Model\User\Console;
use OCA\Polls\Model\User\Cron;
use OCA\Polls\Model\User\Ghost;
use OCA\Polls\Model\UserBase;
use OCP\ISession;
use OCP\IUserSession;

class UserSession {
	/** @var string */
	public const SESSION_KEY_CRON_JOB = 'ncPollsCronJob';
	/** @var string */
	public const SESSION_KEY_SHARE_TOKEN = 'ncPollsPublicToken';
	/** @var string */
	public const CLIENT_ID = 'ncPollsClientId';
	/** @var string */
	public const CLIENT_TZ = 'ncPollsClientTimeZone';
	/** @var string */
	public const CLIENT_LANG = 'ncPollsClientLanguage';
	/** @var string */
	public const TABLE = Share::TABLE;

	protected ?UserBase $currentUser = null;
	private ?string $userId = null;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		protected ISession $session,
		protected IUserSession $userSession,
		protected UserMapper $userMapper,
		protected ShareMapper $shareMapper,
		protected Share $share,
	) {
	}

	/**
	 * Get current user
	 *
	 * Returns a UserBase child for the current (share|nextcloud) user based on
	 * - the logged in user or
	 * - the stored session share token
	 *
	 */
	public function getCurrentUser(): UserBase {
		if (!$this->currentUser) {

			try {
				if ($this->getIsLoggedIn()) {
					$this->currentUser = $this->userMapper->getUserFromUserBase((string)$this->userSession->getUser()?->getUID());
				} elseif ($this->session->get(self::SESSION_KEY_CRON_JOB)) {
					$this->currentUser = new Cron();
				} else {
					$share = $this->shareMapper->findByToken($this->getShareToken());

					$this->currentUser = $share->resolveUser();
					if (!$share->getTimeZoneName()) {
						$clientTz = $this->session->get(self::CLIENT_TZ);
						if ($clientTz) {
							$this->currentUser->setTimeZoneName($clientTz);
						}
					}
					if (!$share->getLanguage()) {
						$clientLang = $this->session->get(self::CLIENT_LANG);
						if ($clientLang) {
							$this->currentUser->setLanguageCode($clientLang);
						}
					}
				}
			} catch (Exception $e) {
				// In case of system jobs, we do not get a valid user, so we return a Ghost user
				// can happen while running cron jobs or during app updates
				$this->currentUser = new Ghost();
			}
		}

		return $this->currentUser;
	}

	public function getCurrentUserId(): string {
		if (defined('OC_CONSOLE')) {
			return 'CONSOLE';
		}

		if ($this->userId === null) {
			$this->userId = $this->getCurrentUser()->getId();
		}

		return $this->userId;
	}

	/**
	 * Get the id of the person who performs the current action
	 *
	 * Commands via occ are performed by the console user (Console::ID). The result is empty, if nobody
	 * can be named, i.e. for background jobs, a missing session or an unregistered visitor of a public share.
	 */
	public function getActorId(): string {
		if ($this->getIsLoggedIn()) {
			return (string)$this->userSession->getUser()?->getUID();
		}

		// Background jobs can be executed by occ as well, but nobody requested them
		if (defined('OC_CONSOLE') && !$this->session->get(self::SESSION_KEY_CRON_JOB)) {
			return Console::ID;
		}

		$user = $this->getCurrentUser();
		// Without a valid session the current user is a Ghost with a random id
		if ($user instanceof Ghost || $user instanceof Cron) {
			return '';
		}
		// The user id of a public share is its token and must not be disclosed
		if ($user->getType() === UserBase::TYPE_PUBLIC) {
			return '';
		}
		return $user->getId();
	}

	/**
	 * Background jobs mark the session while running
	 */
	public function getIsCronJob(): bool {
		return (bool)$this->session->get(self::SESSION_KEY_CRON_JOB);
	}

	public function getIsLoggedIn(): bool {
		return $this->userSession->isLoggedIn();
	}

	public function cleanSession(): void {
		$this->session->remove(self::SESSION_KEY_SHARE_TOKEN);
		$this->share = new Share();
		$this->currentUser = null;
		$this->userId = null;
	}

	/**
	 * Set share token in case user accesses via a share token
	 *
	 * @param string $token
	 */
	public function setShareToken(string $token): void {
		if ($this->getShareToken() !== $token) {
			// invalidate session if token changes
			// $this->cleanSession();
		}
		$this->session->set(self::SESSION_KEY_SHARE_TOKEN, $token);
	}

	/**
	 * Get share token
	 *
	 * Returns the stored session share token
	 *
	 * @return string
	 */
	public function getShareToken(): string {
		return (string)$this->session->get(self::SESSION_KEY_SHARE_TOKEN);
	}

	/**
	 * Has share
	 *
	 * Returns true if a share token is stored in the session
	 *
	 * @return bool
	 */
	public function hasShare(): bool {
		return (bool)$this->getShareToken();
	}

	/**
	 * Get share
	 *
	 * Returns a Share object based on the stored session share token
	 *
	 * @return Share
	 */
	public function getShare(): Share {
		if ($this->hasShare() && $this->share->getToken() !== $this->getShareToken()) {
			$this->share = $this->shareMapper->findByToken($this->getShareToken());
		}
		return $this->share;
	}

	/**
	 * Get share type
	 *
	 * Returns the stored session share type
	 *
	 * @return string
	 */
	public function getShareType(): string {
		if (!$this->hasShare()) {
			return '';
		}

		return $this->getShare()->getType();
	}

	public function getClientId(): string {
		return (string)$this->session->get(self::CLIENT_ID);
	}

	public function getClientIdHashed(): string {
		return Hash::getClientIdHash($this->getClientId());
	}

	public function setClientId(string $clientId): void {
		$this->session->set(self::CLIENT_ID, $clientId);
	}

	public function getClientTimeZoneName(): ?string {
		return $this->session->get(self::CLIENT_TZ);
	}

	public function getClientLanguageName(): ?string {
		return $this->session->get(self::CLIENT_LANG);
	}

	/**
	 * Get client time zone from session or return default time zone
	 * @return DateTimeZone
	 */
	public function getClientTimeZone(): DateTimeZone {
		return new DateTimeZone($this->session->get(self::CLIENT_TZ) ?? date_default_timezone_get());
		// TODO: Use \OCP\IDateTimeZone::getDefaultTimezone() when available (NC33+)
	}

	public function setClientTimeZone(string $clientTimeZone): void {
		$this->session->set(self::CLIENT_TZ, $clientTimeZone);
	}

	public function setClientLanguage(string $clientLanguage): void {
		$this->session->set(self::CLIENT_LANG, $clientLanguage);
	}

}
