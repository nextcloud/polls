<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Model\Settings;

use OCA\Polls\Model\Group\Group;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Model\Settings\SystemSettings;
use OCA\Polls\UserSession;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AppSettingsTest extends TestCase {
	/**
	 * A deleted group must not prevent loading the settings
	 */
	public function testDeletedGroupsAreSkipped(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueType')->willReturn(IAppConfig::VALUE_MIXED);
		$appConfig->method('getValueArray')->willReturn(['deleted-group', 'admin']);

		$appSettings = new AppSettings(
			$appConfig,
			$this->createMock(UserSession::class),
			$this->createMock(SystemSettings::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IAppManager::class),
		);

		$groups = $appSettings->jsonSerialize()[AppSettings::SETTING_ALLOW_COMBO_GROUPS];

		$this->assertSame(['admin'], array_map(static fn (Group $group): string => $group->getId(), $groups));
	}
}
