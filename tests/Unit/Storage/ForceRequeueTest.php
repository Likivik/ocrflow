<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Storage\JobStore;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * [unit] A force-requeue is a new run, not a reset of the run history.
 *
 * Spend is keyed by `(job_id, attempts)`. Resetting `attempts` to zero made
 * the next claim reuse a key that already had a settled booking, so `/book`
 * answered `error_worker_booking_mismatch` and the rescan silently failed for
 * every job that had been charged before.
 */
class ForceRequeueTest extends TestCase
{
	public function testForceRequeueDoesNotResetTheAttemptCounter(): void
	{
		/** @var list<array{0: string, 1: mixed}> $sets */
		$sets = [];

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1 = 1');
		$expr->method('in')->willReturn('1 = 1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(
			static fn ($value): string => is_scalar($value) ? (string) $value : ':p',
		);
		$qb->method('update')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('set')->willReturnCallback(function (string $key, mixed $value) use (&$sets, $qb): IQueryBuilder {
			$sets[] = [$key, $value];

			return $qb;
		});
		$qb->method('executeStatement')->willReturn(1);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$store = new JobStore($db, new \OCA\OcrFlow\Service\RetryPolicy());
		$this->assertSame(['requeued' => [7], 'refused' => []], $store->forceRequeue([7]));

		$columns = array_column($sets, 0);
		$this->assertContains('status', $columns);
		$this->assertContains('force', $columns);
		$this->assertNotContains(
			'attempts',
			$columns,
			'forceRequeue must leave attempts alone: claim increments it, and spend is keyed by (job_id, attempts)',
		);
	}
}
