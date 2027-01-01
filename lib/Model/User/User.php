<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model\User;

use DateTimeZone;
use OCA\Polls\Helper\Container;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Model\UserBase;
use OCP\IUser;
use OCP\IUserManager;

class User extends UserBase {
	/** @var string */
	public const TYPE = 'user';
	/** @var string */
	public const PRINCIPAL_PREFIX = 'principals/users/';

	private IUser $user;
	private bool $preferencesLoaded = false;

	public function __construct(
		string $id,
		string $type = self::TYPE,
	) {
		parent::__construct($id, $type);
		$this->description = $this->l10n->t('User');

		$this->setUp();
	}

	/**
	 * setUp
	 */
	private function setUp(): void {
		$this->user = Container::queryClass(IUserManager::class)->get($this->id);
		// $this->appSettings = Container::queryClass(AppSettings::class);
		$this->displayName = $this->user->getDisplayName();
	}

	/**
	 * Load the user's preferences not before they are needed, because every user costs a query
	 */
	private function loadPreferences(): void {
		if ($this->preferencesLoaded) {
			return;
		}
		$this->preferencesLoaded = true;
		$this->emailAddress = (string)$this->user->getEmailAddress();
		$this->languageCode = $this->config->getUserValue($this->id, 'core', 'lang');
		$this->localeCode = $this->config->getUserValue($this->id, 'core', 'locale');
		$this->timeZoneName = $this->config->getUserValue($this->id, 'core', 'timezone');
	}

	public function getEmailAddress(): string {
		$this->loadPreferences();
		return parent::getEmailAddress();
	}

	public function getLanguageCode(): string {
		$this->loadPreferences();
		return parent::getLanguageCode();
	}

	public function getLocaleCode(): string {
		$this->loadPreferences();
		return parent::getLocaleCode();
	}

	public function getTimeZone(): DateTimeZone {
		$this->loadPreferences();
		return parent::getTimeZone();
	}

	public function getTimeZoneName(): string {
		$this->loadPreferences();
		return parent::getTimeZoneName();
	}

	public function setLanguageCode(string $languageCode): void {
		$this->loadPreferences();
		parent::setLanguageCode($languageCode);
	}

	public function setTimeZoneName(string $timeZoneName): void {
		$this->loadPreferences();
		parent::setTimeZoneName($timeZoneName);
	}

	public function getInternalUserId(): ?string {
		return $this->getId();
	}

	public function getIsDisabled(): bool {
		return !$this->user->isEnabled();
	}

	public function getDescription(): string {
		if ($this->getEmailAddress()) {
			return $this->getEmailAddress();
		}
		return $this->description;
	}

	public function getPrincipalUri(): string {
		return self::PRINCIPAL_PREFIX . $this->getId();
	}

	public function getIsUnrestrictedPollOwner(): bool {
		// Unrestricted owner setting enabled globally?
		if ($this->appSettings->getBooleanSetting(AppSettings::SETTING_UNRESTRICTED_POLL_OWNER)) {
			return true;
		}

		// Unrestricted owner setting enabled for groups this user is member of?
		$groups = $this->appSettings->getGroupSetting(AppSettings::SETTING_UNRESTRICTED_POLL_OWNER_GROUPS);
		if ($this->getIsInGroupArray($groups)) {
			return true;
		}
		return false;
	}

	public function getIsAdmin(): bool {
		return $this->groupManager->isAdmin($this->getId());
	}

	public function getIsInGroup(string $groupName): bool {
		return $this->groupManager->isInGroup($this->getId(), $groupName);
	}

	/**
	 * @return string[]
	 */
	public function getGroupIds(): array {
		return $this->groupManager->getUserGroupIds($this->user);
	}

	public function getIsInGroupArray(array $groupNames): bool {
		if (!($this instanceof User)) {
			return false;
		}

		foreach ($groupNames as $groupName) {
			if ($this->getIsInGroup($groupName)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return User[]
	 *
	 * @psalm-return list<User>
	 */
	public static function search(string $query = '', array $skip = []): array {
		$users = [];

		foreach (Container::queryClass(IUserManager::class)->search($query) as $user) {
			if (!in_array($user->getUID(), $skip)) {
				$users[] = new self($user->getUID());
			}
		}
		return $users;
	}
}
