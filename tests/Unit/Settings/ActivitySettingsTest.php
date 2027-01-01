<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Settings;

use OCA\Polls\Event\CommentEvent;
use OCA\Polls\Event\OptionEvent;
use OCA\Polls\Event\PollAutoDeletedEvent;
use OCA\Polls\Event\PollEvent;
use OCA\Polls\Event\ShareEvent;
use OCA\Polls\Event\VoteEvent;
use OCA\Polls\Filter\ActivityFilter;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Service\ActivityService;
use OCA\Polls\Settings\Activity\AutoDeletedSetting;
use OCA\Polls\Settings\Activity\InvitationSetting;
use OCA\Polls\Settings\Activity\VoteSetting;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ActivitySettingsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		// registers the settings of info.xml
		Server::get(IAppManager::class)->loadApp('polls');
	}

	public static function eventClassProvider(): array {
		return [
			[CommentEvent::class],
			[OptionEvent::class],
			[PollEvent::class],
			[ShareEvent::class],
			[VoteEvent::class],
		];
	}

	#[DataProvider('eventClassProvider')]
	public function testSettingIsRegisteredAndDisabledByDefault(string $eventClass): void {
		$setting = Server::get(IManager::class)->getSettingById($eventClass::ACTIVITY_TYPE);

		$this->assertSame('polls', $setting->getGroupIdentifier());
		$this->assertFalse($setting->isDefaultEnabledMail());
		$this->assertFalse($setting->isDefaultEnabledNotification());
	}

	/**
	 * Activities created by former versions use the event id as type
	 */
	#[DataProvider('eventClassProvider')]
	public function testFilterAndMessagesCoverAllEvents(string $eventClass): void {
		$types = Server::get(ActivityFilter::class)->filterTypes([]);

		foreach ((new ReflectionClass($eventClass))->getConstants() as $name => $value) {
			$this->assertContains($value, $types, $name);
			if ($name === 'ACTIVITY_TYPE' || $value === ShareEvent::ADD_PUBLIC) {
				continue;
			}
			foreach ([$eventClass::ACTIVITY_TYPE, $value] as $type) {
				$activity = Server::get(IManager::class)->generateEvent();
				$activity->setApp('polls')->setType($type)->setAuthor('bob')->setSubject($value);
				$message = Server::get(ActivityService::class)->getActivityMessage($activity, 'en');
				$this->assertStringNotContainsString('indescribable', $message, $name);
			}
		}
	}

	public function testInvitationMailsCanNotBeDisabled(): void {
		$setting = Server::get(IManager::class)->getSettingById(InvitationSetting::IDENTIFIER);

		$this->assertSame('polls', $setting->getGroupIdentifier());
		$this->assertFalse($setting->canChangeMail());
		$this->assertTrue($setting->isDefaultEnabledMail());
		$this->assertTrue($setting->canChangeNotification());
		$this->assertTrue($setting->isDefaultEnabledNotification());
	}

	public function testAutomaticDeletionCanAlwaysBeChosen(): void {
		$this->assertInstanceOf(
			AutoDeletedSetting::class,
			Server::get(IManager::class)->getSettingById(PollAutoDeletedEvent::ACTIVITY_TYPE),
		);
		$this->assertContains(PollAutoDeletedEvent::ACTIVITY_TYPE, Server::get(ActivityFilter::class)->filterTypes([]));

		$appSettings = $this->createMock(AppSettings::class);
		$appSettings->method('getUseActivity')->willReturn(false);
		$setting = new AutoDeletedSetting($this->createMock(IL10N::class), $appSettings);

		$this->assertTrue($setting->canChangeMail());
		$this->assertTrue($setting->isDefaultEnabledMail());
		$this->assertTrue($setting->canChangeNotification());
		$this->assertFalse($setting->isDefaultEnabledNotification());
	}

	public function testSettingsDependOnActivityUsage(): void {
		foreach ([true, false] as $useActivity) {
			$appSettings = $this->createMock(AppSettings::class);
			$appSettings->method('getUseActivity')->willReturn($useActivity);
			$setting = new VoteSetting($this->createMock(IL10N::class), $appSettings);

			$this->assertSame($useActivity, $setting->canChangeMail());
			$this->assertSame($useActivity, $setting->canChangeNotification());
		}
	}
}
