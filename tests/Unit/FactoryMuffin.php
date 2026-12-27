<?php
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Polls\Tests\Unit;

use League\FactoryMuffin\FactoryMuffin as OriginalFactoryMuffin;
use OCP\AppFramework\Db\Entity;

class FactoryMuffin extends OriginalFactoryMuffin {
	/**
	 * Generate and set the model attributes.
	 * NOTE: Patch the original method to support dynamic setter and getter
	 *        of the OCP\AppFramework\Db\Entity class
	 *
	 * @param object $model The model instance.
	 * @param array $attr The model attributes.
	 * @param callable|null $setter Custom setter of the definition (preparation for factory-muffin 4.x).
	 *
	 * @return void
	 */
	protected function generate($model, array $attr = [], ?callable $setter = null): void {
		foreach ($attr as $key => $kind) {
			$value = $this->factory->generate($kind, $model, $this);

			if ($setter) {
				$setter($model, (string)$key, $value);
				continue;
			}

			$method = 'set' . ucfirst(static::camelize((string)$key));
			// check if there is a setter and use it instead
			if ($model instanceof Entity && is_callable([$model, $method])) {
				$model->$method($value);
			} elseif (method_exists($model, $method) && is_callable([$model, $method])) {
				$model->$method($value);
			} else {
				$model->$key = $value;
			}
		}
	}
}
