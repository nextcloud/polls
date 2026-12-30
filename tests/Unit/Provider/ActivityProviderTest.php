<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\Provider;

use DateTimeZone;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Event\OptionEvent;
use OCA\Polls\Provider\ActivityProvider;
use OCA\Polls\Service\ActivityService;
use OCA\Polls\Tests\Unit\UnitTestCase;
use OCP\Activity\IEventMerger;
use OCP\Activity\IManager;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

class ActivityProviderTest extends UnitTestCase {
	private function getProvider(): ActivityProvider {
		$timeZone = $this->createMock(IDateTimeZone::class);
		$timeZone->method('getTimeZone')->with(false, 'admin')->willReturn(new DateTimeZone('Europe/Berlin'));

		return new ActivityProvider(
			Server::get(IManager::class),
			Server::get(ActivityService::class),
			Server::get(IEventMerger::class),
			Server::get(IFactory::class),
			Server::get(IURLGenerator::class),
			Server::get(ShareMapper::class),
			$this->createMock(IL10N::class),
			Server::get(UserMapper::class),
			$timeZone,
		);
	}

	public static function optionTitles(): array {
		return [
			'whole day' => ['2026-01-10T23:00:00+00:00 - 2026-01-11T23:00:00+00:00', 'January 11, 2026'],
			'whole day with a change to summer time' => ['2026-03-28T23:00:00+00:00 - 2026-03-29T22:00:00+00:00', 'March 29, 2026'],
			'several days' => ['2026-01-10T23:00:00+00:00 - 2026-01-12T23:00:00+00:00', 'January 11, 2026 – January 12, 2026'],
			'time span' => ['2026-01-11T09:00:00+01:00 - 2026-01-11T10:30:00+01:00', 'January 11, 2026, 9:00 AM – 10:30 AM'],
			'without duration' => ['2026-01-11T09:00:00+01:00', 'January 11, 2026, 9:00 AM'],
			'text option' => ['Beer garden - 2026', 'Beer garden - 2026'],
		];
	}

	#[DataProvider('optionTitles')]
	public function testOptionTitle(string $title, string $expected): void {
		$highlight = fn (string $name): array => ['type' => 'highlight', 'id' => '1', 'name' => $name];
		$event = Server::get(IManager::class)->generateEvent()
			->setApp('polls')
			->setType(OptionEvent::ACTIVITY_TYPE)
			->setAuthor('admin')
			->setAffectedUser('admin')
			->setObject('poll', 1)
			->setSubject(OptionEvent::CONFIRM, ['pollTitle' => $highlight('Party'), 'optionTitle' => $highlight($title)]);

		$parsed = $this->getProvider()->parse('en', $event);

		$normalize = fn (string $text): string => str_replace("\u{202F}", ' ', $text);
		$this->assertSame($expected, $normalize($parsed->getRichSubjectParameters()['optionTitle']['name']));
		$this->assertStringContainsString($expected, $normalize($parsed->getParsedSubject()));
	}
}
