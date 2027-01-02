<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Service\StageEvents;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\Ledger;
use OCA\OcrFlow\Storage\SettlementService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * [unit] Unknown pages keep the booked estimate.
 *
 * A settle with no page count (a failure report without `pages`, or a worker
 * that died mid-run) must pass null through to the spend journal: the engine
 * may already have billed. Coercing null to zero refunds units the books must
 * keep. Zero is still a real number, and known positive counts still settle.
 */
class SettlementUnknownPagesTest extends TestCase
{
	private function job(int $attempts): Job
	{
		return Job::fromRow([
			'id' => 9,
			'path' => '/alice/files/scan.pdf',
			'file_id' => 7,
			'status' => 'claimed',
			'etag' => 'e1',
			'size' => 123,
			'engine' => 'tesseract',
			'claim_token' => 'w',
			'pages' => null,
			'chars' => null,
			'error' => null,
			'claimed_at' => 1,
			'reason' => null,
			'retryable' => null,
			'finished_at' => null,
			'reason_code' => null,
			'attempts' => $attempts,
			'created_at' => 1,
			'claim_revision' => null,
		]);
	}

	private function db(): IDBConnection
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1 = 1');
		$expr->method('in')->willReturn('1 = 1');
		$expr->method('isNull')->willReturn('1 = 1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(':p');
		$qb->method('createFunction')->willReturn('0');
		foreach (['select', 'from', 'update', 'insert', 'where', 'andWhere', 'setMaxResults', 'orderBy', 'values', 'setValue', 'set'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('executeStatement')->willReturn(1);
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(false);
		$qb->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return $db;
	}

	private function settlement(Job $job, StoreJournal $spend): SettlementService
	{
		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturn($job);

		$retryPolicy = new RetryPolicy();
		$logger = $this->createMock(LoggerInterface::class);

		return new SettlementService(
			$this->db(),
			$jobs,
			$this->createMock(Ledger::class),
			$retryPolicy,
			$logger,
			new StageEvents($retryPolicy, $logger),
			$spend,
		);
	}

	private function reservedJournal(): StoreJournal
	{
		$spend = new StoreJournal($this->createMock(IDBConnection::class), 2000);
		$spend->reserveForRun('alice', 9, 1, 50);

		return $spend;
	}

	public function testAFailureWithoutPagesKeepsTheBookedUnits(): void
	{
		$spend = $this->reservedJournal();
		$settlement = $this->settlement($this->job(1), $spend);

		$settlement->finish(9, ['status' => 'error', 'reason_code' => 'broken_pdf'], 'w');

		$rows = $spend->all();
		$this->assertSame('spent', $rows[0]['state']);
		$this->assertSame(50, $rows[0]['units'], 'unknown pages are not zero: the booking stands');
		$this->assertSame(50, $spend->todayUnits('alice'));
	}

	public function testAWorkerDeathKeepsTheBookedUnits(): void
	{
		$spend = $this->reservedJournal();
		$job = $this->job(1);
		$settlement = $this->settlement($job, $spend);

		$settlement->recordWorkerDied($job);

		$rows = $spend->all();
		$this->assertSame('spent', $rows[0]['state']);
		$this->assertSame(50, $rows[0]['units'], 'the engine may have billed before the worker died');
		$this->assertSame(50, $spend->todayUnits('alice'));
	}

	public function testZeroPagesStillSettlesToZero(): void
	{
		$spend = $this->reservedJournal();
		$settlement = $this->settlement($this->job(1), $spend);

		$settlement->finish(9, ['status' => 'done', 'pages' => 0], 'w');

		$rows = $spend->all();
		$this->assertSame('spent', $rows[0]['state']);
		$this->assertSame(0, $rows[0]['units'], 'an empty file really cost zero pages');
		$this->assertSame(0, $spend->todayUnits('alice'));
	}

	public function testKnownPositivePagesStillSettleToTheActualCount(): void
	{
		$spend = $this->reservedJournal();
		$settlement = $this->settlement($this->job(1), $spend);

		$settlement->finish(9, ['status' => 'done', 'pages' => 12], 'w');

		$rows = $spend->all();
		$this->assertSame('spent', $rows[0]['state']);
		$this->assertSame(12, $rows[0]['units'], 'known pages replace the estimate');
		$this->assertSame(12, $spend->todayUnits('alice'));
	}
}
