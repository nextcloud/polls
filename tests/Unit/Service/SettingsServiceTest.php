<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Service;

use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\SettingsService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SettingsServiceTest extends TestCase {
	private AppSettings&MockObject $appSettings;
	private IEventDispatcher&MockObject $eventDispatcher;
	private SettingsService $settingsService;

	protected function setUp(): void {
		parent::setUp();
		$this->appSettings = $this->createMock(AppSettings::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->settingsService = new SettingsService($this->appSettings, $this->eventDispatcher);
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

	public function testWriteAppSettingsLogsChangedKeys(): void {
		$this->appSettings->method('jsonSerialize')->willReturnOnConsecutiveCalls(
			[AppSettings::SETTING_ALLOW_PUBLIC_SHARES => true, AppSettings::SETTING_ALLOW_POLL_CREATION => true, AppSettings::SETTING_DISCLAIMER => '', 'finalPrivacyUrl' => 'a'],
			[AppSettings::SETTING_ALLOW_PUBLIC_SHARES => false, AppSettings::SETTING_ALLOW_POLL_CREATION => true, AppSettings::SETTING_DISCLAIMER => '', 'finalPrivacyUrl' => 'b'],
		);
		$events = [];
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (CriticalActionPerformedEvent $event) use (&$events): void {
				$events[] = $event;
			});

		$this->settingsService->writeAppSettings($this->settings([AppSettings::SETTING_ALLOW_PUBLIC_SHARES => false]));

		$this->assertSame(['changedKeys' => AppSettings::SETTING_ALLOW_PUBLIC_SHARES], $events[0]->getParameters());
		if (method_exists($events[0], 'getOperation')) {
			$this->assertSame('polls.app_settings.updated', $events[0]->getOperation());
		}
	}

	public function testWriteAppSettingsWithoutChangesLogsNothing(): void {
		$this->appSettings->method('jsonSerialize')->willReturn([AppSettings::SETTING_ALLOW_PUBLIC_SHARES => true]);
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->settingsService->writeAppSettings($this->settings());
	}
}
