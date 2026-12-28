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
use OCA\Polls\Model\User\Console;
use OCA\Polls\Model\User\Ghost;
use OCA\Polls\Model\UserBase;
use OCA\Polls\Service\ActivityService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IEventMerger;
use OCP\Activity\IManager as ActivityManager;
use OCP\Activity\IProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * @psalm-suppress UnusedClass
 */
class ActivityProvider implements IProvider {
	public function __construct(
		protected ActivityManager $activityManager,
		protected ActivityService $activityService,
		protected IEventMerger $eventMerger,
		protected IFactory $transFactory,
		protected IURLGenerator $urlGenerator,
		protected ShareMapper $shareMapper,
		protected IL10N $l10n,
		protected UserMapper $userMapper,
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

	private function patchParameters(array $parameters) : array {
		// add an ugly fix, because there are some activities that have misconfigured poll references
		// the poll can exist as $parameters['poll'] or as $parameters['pollTitle']
		// fix it to $parameters['pollTitle'] for consistency
		// this to avoid massive translation changes in transifex

		if (isset($parameters['poll']) && !isset($parameters['pollTitle'])) {
			$parameters['pollTitle'] = $parameters['poll'];
		}

		return $parameters;
	}

	protected function setSubjects(IEvent $event, string $subject): void {
		$parameters = $this->patchParameters($event->getSubjectParameters());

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
