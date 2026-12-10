<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Tests\Unit\AuditLog;

use OCA\Polls\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	public function testOperationIdsMatchServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
			$this->assertStringStartsWith('polls.', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::PollDeleted->event('Poll %s of user %s was deleted', ['pollId' => 1, 'owner' => 'alice']);

		$this->assertSame('Poll %s of user %s was deleted', $event->getLogMessage());
		$this->assertSame(['pollId' => 1, 'owner' => 'alice'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		$this->assertOperation(Operation::PollDeleted, $event);
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::ShareDeleted->event('Share %s of type %s for %s in poll %s was deleted', ['shareId' => 3, 'shareType' => 'public', 'userId' => null, 'pollId' => 1]);

		$this->assertSame(['shareId' => 3, 'shareType' => 'public', 'userId' => '', 'pollId' => 1], $event->getParameters());
	}

	private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			$this->assertSame($operation->value, $event->getOperation());
		}
	}
}
