<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Event\AppSettingsUpdatedEvent;
use OCA\Polls\Exceptions\InvalidSettingsException;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\SettingsService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroupManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsServiceTest extends TestCase {
	private AppSettings&MockObject $appSettings;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IGroupManager&MockObject $groupManager;
	private IAppConfig&MockObject $appConfig;
	private LoggerInterface&MockObject $logger;
	private SettingsService $settingsService;

	protected function setUp(): void {
		parent::setUp();
		$this->appSettings = $this->createMock(AppSettings::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('groupExists')->willReturnCallback(static fn (string $gid): bool => match ($gid) {
			'unavailable' => throw new \RuntimeException('Server not available'),
			default => $gid === 'admin',
		});
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->settingsService = new SettingsService($this->appSettings, $this->eventDispatcher, $this->groupManager, $this->appConfig, $this->logger);
	}

	private function settings(array $overrides = []): array {
		return array_merge([
			AppSettings::SETTING_SHOW_MAIL_ADDRESSES => false,
			AppSettings::SETTING_ALLOW_PUBLIC_SHARES => true,
			AppSettings::SETTING_ALLOW_COMBO => true,
			AppSettings::SETTING_ALLOW_ALL_ACCESS => true,
			AppSettings::SETTING_ALLOW_POLL_CREATION => true,
			AppSettings::SETTING_ALLOW_POLL_DOWNLOAD => true,
			AppSettings::SETTING_AUTO_ARCHIVE => false,
			AppSettings::SETTING_AUTO_DELETE => false,
			AppSettings::SETTING_SHOW_LOGIN => true,
			AppSettings::SETTING_USE_ACTIVITY => false,
			AppSettings::SETTING_USE_SITE_LEGAL => true,
			AppSettings::SETTING_LEGAL_TERMS_IN_EMAIL => false,
			AppSettings::SETTING_LOAD_POLLS_IN_NAVIGATION => true,
			AppSettings::SETTING_UNRESTRICTED_POLL_OWNER => false,
			AppSettings::SETTING_SHOW_MAIL_ADDRESSES_GROUPS => [],
			AppSettings::SETTING_ALLOW_ALL_ACCESS_GROUPS => [],
			AppSettings::SETTING_ALLOW_PUBLIC_SHARES_GROUPS => [],
			AppSettings::SETTING_ALLOW_COMBO_GROUPS => [],
			AppSettings::SETTING_ALLOW_POLL_CREATION_GROUPS => [],
			AppSettings::SETTING_ALLOW_POLL_DOWNLOAD_GROUPS => [],
			AppSettings::SETTING_UNRESTRICTED_POLL_OWNER_GROUPS => [],
			AppSettings::SETTING_AUTO_ARCHIVE_OFFSET_DAYS => 30,
			AppSettings::SETTING_AUTO_DELETE_OFFSET_DAYS => 30,
			AppSettings::SETTING_UPDATE_TYPE => AppSettings::SETTING_UPDATE_TYPE_NO_POLLING,
			AppSettings::SETTING_PRIVACY_URL => '',
			AppSettings::SETTING_IMPRINT_URL => '',
			AppSettings::SETTING_DISCLAIMER => '',
		], $overrides);
	}

	public function testWriteAppSettingsDispatchesChangedKeys(): void {
		$this->appSettings->method('jsonSerialize')->willReturnOnConsecutiveCalls(
			[AppSettings::SETTING_ALLOW_PUBLIC_SHARES => true, AppSettings::SETTING_ALLOW_POLL_CREATION => true, AppSettings::SETTING_DISCLAIMER => '', 'finalPrivacyUrl' => 'a'],
			[AppSettings::SETTING_ALLOW_PUBLIC_SHARES => false, AppSettings::SETTING_ALLOW_POLL_CREATION => true, AppSettings::SETTING_DISCLAIMER => '', 'finalPrivacyUrl' => 'b'],
		);
		$events = [];
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (AppSettingsUpdatedEvent $event) use (&$events): void {
				$events[] = $event;
			});

		$this->settingsService->writeAppSettings($this->settings([AppSettings::SETTING_ALLOW_PUBLIC_SHARES => false]));

		$this->assertSame([AppSettings::SETTING_ALLOW_PUBLIC_SHARES], $events[0]->getChangedKeys());
	}

	public function testWriteAppSettingsWithoutChangesDispatchesNothing(): void {
		$this->appSettings->method('jsonSerialize')->willReturn([AppSettings::SETTING_ALLOW_PUBLIC_SHARES => true]);
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->settingsService->writeAppSettings($this->settings());
	}

	public function testMissingSettingsStayUnchanged(): void {
		$this->appSettings->expects($this->once())->method('setBooleanSetting')->with(AppSettings::SETTING_ALLOW_COMBO, false);
		$this->appSettings->expects($this->never())->method('setGroupSetting');
		$this->appSettings->expects($this->never())->method('setIntegerSetting');
		$this->appSettings->expects($this->never())->method('setStringSetting');

		$this->settingsService->writeAppSettings([AppSettings::SETTING_ALLOW_COMBO => false, 'unknown' => 1]);
	}

	/**
	 * Nothing must be written, if a single value is invalid
	 */
	public function testInvalidSettingsAreRejectedCompletely(): void {
		foreach (['setBooleanSetting', 'setGroupSetting', 'setIntegerSetting', 'setStringSetting'] as $method) {
			$this->appSettings->expects($this->never())->method($method);
		}
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		try {
			$this->settingsService->writeAppSettings($this->settings([
				AppSettings::SETTING_ALLOW_COMBO => null,
				AppSettings::SETTING_ALLOW_COMBO_GROUPS => ['admin'],
				AppSettings::SETTING_ALLOW_POLL_CREATION_GROUPS => [['id' => 'admin'], ['id' => 'deleted']],
				AppSettings::SETTING_AUTO_DELETE_OFFSET_DAYS => '',
				AppSettings::SETTING_UPDATE_TYPE => 'sometimes',
				AppSettings::SETTING_DISCLAIMER => 5,
			]));
			$this->fail('Invalid settings were accepted');
		} catch (InvalidSettingsException $e) {
			$this->assertSame(400, $e->getStatus());
			$this->assertSame(
				'Invalid settings: allowCombo (boolean expected), comboGroups (list of existing groups expected), '
				. 'pollCreationGroups (list of existing groups expected), '
				. 'autoDeleteOffset (integer expected), updateType (longPolling or noPolling or periodicPolling expected), '
				. 'disclaimer (string expected)',
				$e->getMessage(),
			);
		}
	}

	public function testExistingGroupsAreWrittenByTheirId(): void {
		$this->appSettings->expects($this->once())->method('setGroupSetting')->with(AppSettings::SETTING_ALLOW_COMBO_GROUPS, ['admin']);

		$this->settingsService->writeAppSettings([AppSettings::SETTING_ALLOW_COMBO_GROUPS => [['id' => 'admin', 'displayName' => 'Admins']]]);
	}

	public function testDeletedGroupIsRemovedFromAllSettings(): void {
		$this->appSettings->method('getGroupSetting')->willReturnCallback(static fn (string $key): array => match ($key) {
			AppSettings::SETTING_ALLOW_COMBO_GROUPS => ['deleted', 'admin'],
			AppSettings::SETTING_UNRESTRICTED_POLL_OWNER_GROUPS => ['deleted'],
			default => ['admin'],
		});
		$written = [];
		$this->appSettings->method('setGroupSetting')->willReturnCallback(function (string $key, array $value) use (&$written): void {
			$written[$key] = $value;
		});
		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with($this->callback(
			function (AppSettingsUpdatedEvent $event) use (&$written): bool {
				return $event->getChangedKeys() === array_keys($written) && $event->getRemovedGroup() === 'deleted';
			},
		));

		$this->settingsService->removeGroup('deleted');

		$this->assertEquals([
			AppSettings::SETTING_ALLOW_COMBO_GROUPS => ['admin'],
			AppSettings::SETTING_UNRESTRICTED_POLL_OWNER_GROUPS => [],
		], $written);
	}

	public function testGroupIsRemovedFromCurrentSettings(): void {
		$groupIds = ['deleted'];
		$this->appConfig->expects($this->once())->method('clearCache')->willReturnCallback(static function () use (&$groupIds): void {
			$groupIds = ['deleted', 'added'];
		});
		$this->appSettings->method('getGroupSetting')->willReturnCallback(static function () use (&$groupIds): array {
			return $groupIds;
		});
		$this->appSettings->expects($this->exactly(count(AppSettings::GROUP_SETTINGS)))
			->method('setGroupSetting')
			->with($this->anything(), ['added']);

		$this->settingsService->removeGroup('deleted');
	}

	public function testRemovingUnusedGroupChangesNothing(): void {
		$this->appSettings->method('getGroupSetting')->willReturn(['admin']);
		$this->appSettings->expects($this->never())->method('setGroupSetting');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->settingsService->removeGroup('deleted');
	}

	/**
	 * @return array<string, array{bool, bool, array<string, string>, bool}>
	 */
	public static function ldapStates(): array {
		return [
			'never installed' => [false, false, [], true],
			'active' => [true, true, ['s01ldap_configuration_active' => '1', 's01ldap_host' => ''], true],
			'app or all configurations disabled' => [true, false, ['s01ldap_configuration_active' => '0'], false],
			'one configuration disabled' => [true, true, ['s01ldap_configuration_active' => '1', 's02ldap_configuration_active' => '0'], false],
		];
	}

	/**
	 * @dataProvider ldapStates
	 */
	public function testMissingGroupsAreRemovedUnlessLdapIsInactive(bool $installed, bool $active, array $ldapConfig, bool $removed): void {
		$this->appConfig->method('hasKey')->with('user_ldap', 'installed_version')->willReturn($installed);
		$this->appConfig->method('getKeys')->with('user_ldap')->willReturn(array_keys($ldapConfig));
		$this->appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key): string => $ldapConfig[$key]);
		$this->groupManager->method('isBackendUsed')->willReturn($active);
		$this->appSettings->method('getGroupSetting')->willReturnCallback(static fn (string $key): array => match ($key) {
			AppSettings::SETTING_ALLOW_COMBO_GROUPS => ['deleted', 'admin'],
			default => ['admin'],
		});
		$this->appSettings->expects($this->exactly($removed ? 1 : 0))->method('setGroupSetting')->with(AppSettings::SETTING_ALLOW_COMBO_GROUPS, ['admin']);
		$this->logger->expects($this->once())->method('warning');

		$this->settingsService->removeMissingGroups();
	}

	/**
	 * Groups must not be treated as deleted, if their backend is not available
	 */
	public function testNothingIsRemovedIfGroupBackendFails(): void {
		$this->appSettings->method('getGroupSetting')->willReturn(['deleted', 'unavailable']);
		$this->appSettings->expects($this->never())->method('setGroupSetting');
		$this->logger->expects($this->once())->method('error');

		$this->settingsService->removeMissingGroups();
	}

	public function testAllWritableSettingsHaveAType(): void {
		$this->assertEqualsCanonicalizing(array_keys($this->settings()), array_merge(
			AppSettings::BOOLEAN_SETTINGS,
			AppSettings::GROUP_SETTINGS,
			AppSettings::INTEGER_SETTINGS,
			AppSettings::STRING_SETTINGS,
			array_keys(AppSettings::ENUM_SETTINGS),
		));
	}
}
