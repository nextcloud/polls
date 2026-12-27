<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Model\User;

use OCA\Polls\Helper\Container;
use OCA\Polls\Model\UserBase;

/**
 * User, who acts via occ command
 */
class Console extends UserBase {
	/** @var string */
	public const TYPE = 'console';
	/** @var string Brackets are not allowed in user ids, so this can't be mistaken for an account */
	public const ID = '[console]';

	protected string $richObjectType = 'highlight';

	public function __construct() {
		parent::__construct(self::ID, self::TYPE);
	}

	/**
	 * Set the language code first, if the name is addressed to someone else than the current user
	 */
	public function getDisplayName(): string {
		return Container::getL10N($this->languageCode ?: null)->t('Console User');
	}

	public function getIsSystemUser(): bool {
		return true;
	}

}
