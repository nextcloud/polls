<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Provider;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\ShareMapper;
use OCA\Polls\Db\UserMapper;
use OCA\Polls\Model\DateInterval;
use OCA\Polls\Model\DateTimeImmutable;
use OCA\Polls\Model\DateTimeIntervalText;
use OCA\Polls\Model\User\Console;
use OCA\Polls\Model\User\Ghost;
use OCA\Polls\Model\UserBase;
use OCA\Polls\Service\ActivityService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IEventMerger;
use OCP\Activity\IManager as ActivityManager;
use OCP\Activity\IProvider;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * @psalm-suppress UnusedClass
 */
class ActivityProvider implements IProvider {
	private const ISO_DATE_TIME = '\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}';

	public function __construct(
		protected ActivityManager $activityManager,
		protected ActivityService $activityService,
		protected IEventMerger $eventMerger,
		protected IFactory $transFactory,
		protected IURLGenerator $urlGenerator,
		protected ShareMapper $shareMapper,
		protected IL10N $l10n,
		protected UserMapper $userMapper,
		protected IDateTimeZone $dateTimeZone,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null) {
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}

		$this->l10n = $this->transFactory->get($event->getApp(), $language);
		$event->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath($event->getApp(), 'polls-dark.svg')));
		$subject = $this->activityService->getActivityMessage($event, $language, $this->activityManager->isFormattingFilteredObject());
		if (!$subject) {
			throw new UnknownActivityException();
		}
		$this->setSubjects($event, $subject);
		return $event;
	}

	private function getActorParameter(IEvent $event): array {
		if ($event->getAuthor() === '') {
			// Nobody can be named, i.e. for background jobs
			return [
				'type' => 'highlight',
				'id' => 'unknown',
				'name' => $this->l10n->t('Someone'),
			];
		}

		/** @psalm-suppress RedundantCast */
		$actor = $this->userMapper->getUser($event->getAuthor(), (int)$event->getObjectId());

		if ($actor instanceof Console) {
			$actor->setLanguageCode($this->l10n->getLanguageCode());
			return $actor->getRichObjectString();
		}

		if ($actor instanceof Ghost) {
			$actor = new UserBase($actor->getId(), UserBase::TYPE_GUEST, $actor->getDisplayName(), 'An unknown participant');
		}

		return [
			'type' => $actor->getSimpleType(),
			'id' => $actor->getId(),
			'name' => $actor->getDisplayName(),
		];
	}

	private function patchParameters(array $parameters, string $userId) : array {
		// add an ugly fix, because there are some activities that have misconfigured poll references
		// the poll can exist as $parameters['poll'] or as $parameters['pollTitle']
		// fix it to $parameters['pollTitle'] for consistency
		// this to avoid massive translation changes in transifex

		if (isset($parameters['poll']) && !isset($parameters['pollTitle'])) {
			$parameters['pollTitle'] = $parameters['poll'];
		}

		if (isset($parameters['optionTitle']['name'])) {
			$parameters['optionTitle']['name'] = $this->getLocalizedOptionTitle($parameters['optionTitle']['name'], $userId);
		}

		return $parameters;
	}

	/**
	 * The title of a date option is stored as "<start>" or "<start> - <end>" with ISO 8601 timestamps
	 * Display it in the language and time zone of the user, who gets the activity
	 */
	private function getLocalizedOptionTitle(string $title, string $userId): string {
		if (!preg_match('/^(' . self::ISO_DATE_TIME . ')(?: - (' . self::ISO_DATE_TIME . '))?$/', $title, $matches)) {
			return $title;
		}

		/** @psalm-suppress TooManyArguments The user is supported since Nextcloud 32, Nextcloud 31 uses the current user */
		$timeZone = $this->dateTimeZone->getTimeZone(false, $userId !== '' ? $userId : null);
		$start = (new DateTimeImmutable($matches[1]))->setTimezone($timeZone);
		$end = (new DateTimeImmutable($matches[2] ?? $matches[1]))->setTimezone($timeZone);

		return (new DateTimeIntervalText($this->l10n, true))
			->setStartDateTime($start)
			->setInterval(new DateInterval($start->diff($end)->format('P%yY%mM%dDT%hH%iM%sS')))
			->getLocalizedDateTimeString();
	}

	protected function setSubjects(IEvent $event, string $subject): void {
		$parameters = $this->patchParameters($event->getSubjectParameters(), $event->getAffectedUser());

		$parameters['actor'] = $this->getActorParameter($event);

		$placeholders = $replacements = [];
		foreach ($parameters as $placeholder => $parameter) {
			$placeholders[] = '{' . $placeholder . '}';
			$replacements[] = $parameter['name'];
		}
		$event->setParsedSubject(str_replace($placeholders, $replacements, $subject))
			->setRichSubject($subject, $parameters);
	}
}
