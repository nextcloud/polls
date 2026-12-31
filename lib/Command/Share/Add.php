<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Command\Share;

use OC\Core\Command\Base;
use OCA\Polls\AppInfo\Application;
use OCA\Polls\Db\Poll;
use OCA\Polls\Db\Share;
use OCA\Polls\Model\UserBase;
use OCP\AppFramework\Db\DoesNotExistException;
use Stecman\Component\Symfony\Console\BashCompletion\CompletionContext;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @psalm-api
 */
class Add extends Base {
	use TShareCommand;

	protected function configure(): void {
		$this
			->setName(Application::APP_ID . ':share:add')
			->setDescription('Invites users to a poll')
			->addArgument(
				'id',
				InputArgument::REQUIRED,
				'ID of the poll to invite users to'
			)->addOption(
				'user',
				null,
				InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
				'Invites the given users to the poll'
			)->addOption(
				'group',
				null,
				InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
				'Invites all members of the given groups to the poll'
			)->addOption(
				'email',
				null,
				InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
				'Sends invitation e-mails to the given addresses to participate in the poll'
			);
	}

	/**
	 * @psalm-suppress PossiblyUnusedParam
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$pollId = (int)$input->getArgument('id');
		$users = $input->getOption('user');
		$groups = $input->getOption('group');
		$emails = $input->getOption('email');

		try {
			$poll = $this->pollMapper->get($pollId);
		} catch (DoesNotExistException $e) {
			$output->writeln('<error>Poll not found.</error>');
			return 1;
		}

		$this->invite($poll, UserBase::TYPE_USER, $users);
		$this->invite($poll, UserBase::TYPE_GROUP, $groups);
		$this->invite($poll, UserBase::TYPE_EMAIL, $emails);

		$output->writeln('<info>Users successfully invited to poll.</info>');
		return 0;
	}

	/**
	 * Share the poll, but do not invite anybody twice
	 *
	 * @param string[] $ids User ids, group ids or email addresses
	 * @psalm-suppress UnusedMethod
	 */
	private function invite(Poll $poll, string $type, array $ids): void {
		foreach ($ids as $id) {
			// Returns the existing share of a user or group
			$share = $this->findByEmailAddress($poll, $type, $id)
				?? $this->shareService->add($poll->getId(), $type, $id);

			if (!$share->getInvitationSent()) {
				$this->shareService->sendInvitation($share);
			}
		}
	}

	/**
	 * External shares get a random user id, so they can only be found by their email address
	 *
	 * @psalm-suppress UnusedMethod
	 */
	private function findByEmailAddress(Poll $poll, string $type, string $emailAddress): ?Share {
		if ($type !== UserBase::TYPE_EMAIL) {
			return null;
		}
		foreach ($this->shareMapper->findByPoll($poll->getId()) as $share) {
			if ($share->getType() === UserBase::TYPE_EXTERNAL && $share->getEmailAddress() === $emailAddress) {
				return $share;
			}
		}
		return null;
	}

	/**
	 * @psalm-suppress PossiblyUnusedParam
	 */
	public function completeOptionValues($optionName, CompletionContext $context) {
		return match ($optionName) {
			'user' => $this->completeUserValues($context),
			'group' => $this->completeGroupValues($context),
			default => parent::completeOptionValues($optionName, $context),
		};
	}
}
