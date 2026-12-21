<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Storage\Ledger;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The skip write persists the worker's foreign_source on the file ledger.
 */
class ForeignSourceLedgerTest extends TestCase
{
	/** @var list<mixed> */
	private array $bound = [];

	private function ledger(): Ledger
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1 = 1');
		$expr->method('in')->willReturn('1 = 1');
		$expr->method('isNull')->willReturn('1 = 1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(function ($value = null, $type = null) {
			$this->bound[] = $value;
			return ':p';
		});
		foreach (['select', 'from', 'where', 'andWhere', 'setMaxResults', 'orderBy', 'update', 'insert', 'values', 'set', 'addOrderBy', 'groupBy'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('executeStatement')->willReturn(1);
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('fetchAll')->willReturn([]);
		$qb->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return new Ledger($db, new RetryPolicy());
	}

	private function job(): Job
	{
		return Job::fromRow([
			'id' => 9, 'path' => '/alice/files/scan.pdf', 'file_id' => 7, 'status' => 'claimed',
			'etag' => 'e1', 'size' => 123, 'engine' => 'genius', 'claim_token' => 'w',
			'pages' => null, 'chars' => null, 'error' => null, 'claimed_at' => 1,
			'reason' => null, 'retryable' => null, 'finished_at' => null,
			'reason_code' => null, 'attempts' => 1, 'created_at' => 1,
		]);
	}

	public function testSkipWritePersistsForeignSourceFromWorkerPayload(): void
	{
		$this->ledger()->recordFile($this->job(), 'skipped', [
			'reason' => 'suspected foreign text layer',
			'reason_code' => 'skip_ocred_by_suspected_foreign',
			'foreign_source' => 'Genius Scan',
		]);

		$this->assertContains('Genius Scan', $this->bound, 'the raw worker foreign_source must reach ocrflow_files');
	}

	public function testAnEmptyForeignSourceIsStoredAsNull(): void
	{
		$this->ledger()->recordFile($this->job(), 'skipped', [
			'reason_code' => 'skip_ocred_by_suspected_foreign',
			'foreign_source' => '   ',
		]);

		$this->assertNotContains('   ', $this->bound, 'whitespace is not a producer');
		$this->assertContains(null, $this->bound);
	}

	public function testForeignKeysNormalizeAndUnknownIsTheFallback(): void
	{
		$this->assertSame('genius-scan', Ledger::foreignKey(' Genius Scan '));
		$this->assertSame('genius-scan', Ledger::foreignKey('genius  scan'));
		$this->assertSame('unknown', Ledger::foreignKey(null));
		$this->assertSame('unknown', Ledger::foreignKey(''));
		$this->assertSame('unknown', Ledger::foreignLabel(null));
		$this->assertSame('Genius Scan', Ledger::foreignLabel('Genius Scan'));
	}
}
