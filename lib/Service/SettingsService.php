<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Service;

use OCA\Polls\Event\AppSettingsUpdatedEvent;
use OCA\Polls\Exceptions\InvalidSettingsException;
use OCA\Polls\Model\Settings\AppSettings;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

class SettingsService {
	private const LDAP_APP_ID = 'user_ldap';
	private const LDAP_GROUP_BACKEND = 'OCA\User_LDAP\Group_Proxy';
	private const LDAP_ACTIVE_KEY_SUFFIX = 'ldap_configuration_active';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private AppSettings $appSettings,
		private IEventDispatcher $eventDispatcher,
		private IGroupManager $groupManager,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Get app settings with extended group information
	 */
	public function getAppSettings(): AppSettings {
		return $this->appSettings;
	}

	/**
	 * Write app settings
	 * Settings, which are not contained, stay unchanged. Unknown settings are ignored.
	 *
	 * @param array $settingsArray Settings to change
	 * @throws InvalidSettingsException if any value is invalid, nothing is written then
	 */
	public function writeAppSettings(array $settingsArray): void {
		$this->validateSettings($settingsArray);
		$previousSettings = $this->appSettings->jsonSerialize();

		foreach ($settingsArray as $key => $value) {
			if (in_array($key, AppSettings::BOOLEAN_SETTINGS, true)) {
				$this->appSettings->setBooleanSetting($key, $value);
			} elseif (in_array($key, AppSettings::GROUP_SETTINGS, true)) {
				$this->appSettings->setGroupSetting($key, array_column($value, 'id'));
			} elseif (in_array($key, AppSettings::INTEGER_SETTINGS, true)) {
				$this->appSettings->setIntegerSetting($key, intval($value));
			} elseif (in_array($key, AppSettings::STRING_SETTINGS, true) || isset(AppSettings::ENUM_SETTINGS[$key])) {
				$this->appSettings->setStringSetting($key, $value);
			}
		}

		$changedKeys = array_keys(array_filter(
			array_intersect_key($this->appSettings->jsonSerialize(), $settingsArray),
			static fn (mixed $value, string $key): bool => json_encode($value) !== json_encode($previousSettings[$key] ?? null),
			ARRAY_FILTER_USE_BOTH,
		));
		if ($changedKeys !== []) {
			$this->eventDispatcher->dispatchTyped(new AppSettingsUpdatedEvent($changedKeys));
		}
	}

	/**
	 * Remove a deleted group from all group settings,
	 * otherwise a new group with the same id would inherit the permissions
	 *
	 * The settings are read from the database, as long running background jobs may have cached outdated ones
	 */
	public function removeGroup(string $groupId): void {
		$this->appConfig->clearCache();
		$changedKeys = [];

		foreach (AppSettings::GROUP_SETTINGS as $key) {
			$groupIds = $this->appSettings->getGroupSetting($key);

			if (in_array($groupId, $groupIds, true)) {
				$this->appSettings->setGroupSetting($key, array_values(array_diff($groupIds, [$groupId])));
				$changedKeys[] = $key;
			}
		}

		if ($changedKeys !== []) {
			$this->eventDispatcher->dispatchTyped(new AppSettingsUpdatedEvent($changedKeys, $groupId));
		}
	}

	/**
	 * Remove all groups, which do not exist anymore, from all group settings
	 * Nothing is removed, if it is not certain, that the groups are deleted
	 */
	public function removeMissingGroups(): void {
		$this->appConfig->clearCache();
		$groupIds = array_merge(...array_map(
			fn (string $key): array => $this->appSettings->getGroupSetting($key),
			AppSettings::GROUP_SETTINGS,
		));

		try {
			// Check all groups, before any of them is removed
			$missingGroupIds = array_filter(
				array_unique($groupIds),
				fn (string $groupId): bool => !$this->groupManager->groupExists($groupId),
			);
		} catch (\Exception $e) {
			$this->logger->error('Deleted groups were not removed from the app settings, because a group backend is not available', ['exception' => $e]);
			return;
		}

		if ($missingGroupIds === []) {
			return;
		}

		if ($this->isLdapInactive()) {
			$this->logger->warning('Missing groups were not removed from the app settings, because user_ldap or one of its configurations is not active. These could be LDAP groups: {groups}', [
				'groups' => implode(', ', $missingGroupIds),
			]);
			return;
		}

		foreach ($missingGroupIds as $groupId) {
			$this->logger->warning('Group {group} does not exist anymore and is removed from the app settings', ['group' => $groupId]);
			$this->removeGroup($groupId);
		}
	}

	/**
	 * LDAP groups can not be found, if user_ldap or the configuration they belong to is disabled.
	 * The installed version remains in the app config, while the app is disabled.
	 */
	private function isLdapInactive(): bool {
		if (!$this->appConfig->hasKey(self::LDAP_APP_ID, 'installed_version', null)) {
			return false;
		}
		if (!$this->groupManager->isBackendUsed(self::LDAP_GROUP_BACKEND)) {
			return true;
		}
		foreach ($this->appConfig->getKeys(self::LDAP_APP_ID) as $key) {
			if (str_ends_with($key, self::LDAP_ACTIVE_KEY_SUFFIX)
				&& $this->appConfig->getValueString(self::LDAP_APP_ID, $key) !== '1') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check all settings, before any of them is written
	 *
	 * @throws InvalidSettingsException listing all invalid settings
	 */
	private function validateSettings(array $settingsArray): void {
		$errors = [];

		foreach ($settingsArray as $key => $value) {
			$expected = match (true) {
				in_array($key, AppSettings::BOOLEAN_SETTINGS, true) => is_bool($value) ? null : 'boolean',
				in_array($key, AppSettings::GROUP_SETTINGS, true) => $this->isGroupList($value) ? null : 'list of existing groups',
				in_array($key, AppSettings::INTEGER_SETTINGS, true) => $this->isInteger($value) ? null : 'integer',
				in_array($key, AppSettings::STRING_SETTINGS, true) => is_string($value) ? null : 'string',
				isset(AppSettings::ENUM_SETTINGS[$key]) => in_array($value, AppSettings::ENUM_SETTINGS[$key], true)
					? null
					: implode(' or ', AppSettings::ENUM_SETTINGS[$key]),
				default => null,
			};

			if ($expected !== null) {
				$errors[$key] = $expected;
			}
		}

		if ($errors !== []) {
			throw new InvalidSettingsException($errors);
		}
	}

	/**
	 * Numeric strings are accepted as well
	 */
	private function isInteger(mixed $value): bool {
		return is_int($value) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false);
	}

	/**
	 * Groups are passed as arrays with at least the id of an existing group
	 */
	private function isGroupList(mixed $value): bool {
		if (!is_array($value)) {
			return false;
		}
		foreach ($value as $group) {
			$groupId = is_array($group) ? $group['id'] ?? null : null;
			if (!is_string($groupId) || !$this->groupManager->groupExists($groupId)) {
				return false;
			}
		}
		return true;
	}
}
