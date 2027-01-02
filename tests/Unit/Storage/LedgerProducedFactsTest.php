<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\Ledger;
use OCA\OcrFlow\Storage\SettlementService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * [unit] A write-back settle records the produced file's facts; the worker's
 * final `result` closes the SOURCE job against the same row and must not wipe
 * them with the source's fallback identity.
 */
class LedgerProducedFactsTest extends TestCase
{
	public function testAResultFinishPreservesProducedFactsRecordedByTheSettle(): void
	{
		$row = [
			'id' => 1,
			'file_id' => 7,
			'path' => '/alice/files/scan.pdf',
			'size' => 123,
			'etag' => 'source-etag',
			'status' => 'skipped',
			'reason' => 'skip_text_native',
			'engine' => null,
			'engine_api' => null,
			'engine_runtime_name' => null,
			'engine_runtime_version' => null,
			'engine_model' => null,
			'stamp_version' => null,
			'settled_sha256' => null,
			'settled_under_lock' => null,
			'mtime' => null,
			'stamp_input_sha256' => null,
			'stamp_produced_at' => null,
			'foreign_source' => null,
		];

		$selected = [];
		$bound = [];
		$pending = [];
		$tokenSeq = 0;

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1 = 1');
		$expr->method('in')->willReturn('1 = 1');
		$expr->method('isNull')->willReturn('1 = 1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('setMaxResults')->willReturnSelf();
		$qb->method('orderBy')->willReturnSelf();
		$qb->method('update')->willReturnSelf();
		$qb->method('insert')->willReturnSelf();
		$qb->method('values')->willReturnSelf();
		$qb->method('select')->willReturnCallback(function (string ...$columns) use (&$selected, $qb): IQueryBuilder {
			$selected = $columns;

			return $qb;
		});
		$qb->method('createNamedParameter')->willReturnCallback(function ($value = null, $type = null) use (&$bound, &$tokenSeq): string {
			$token = ':p' . ++$tokenSeq;
			$bound[$token] = $value;

			return $token;
		});
		$qb->method('set')->willReturnCallback(function (string $column, $parameter) use (&$pending, $qb): IQueryBuilder {
			$pending[$column] = $parameter;

			return $qb;
		});
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(function () use (&$row, &$selected): array|false {
			if ($row === null) {
				return false;
			}
			$visible = [];
			foreach ($selected as $column) {
				$visible[$column] = $row[$column] ?? null;
			}

			return $visible;
		});
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('executeStatement')->willReturnCallback(function () use (&$row, &$bound, &$pending): int {
			foreach ($pending as $column => $token) {
				$row[$column] = $bound[$token] ?? null;
			}
			$pending = [];

			return 1;
		});

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		$policy = new RetryPolicy();
		$ledger = new Ledger($db, $policy);
		$settlement = new SettlementService($db, $this->createMock(JobStore::class), $ledger, $policy);

		// putFile settles the produced bytes.
		$settlement->settleProduced(
			7,
			'/alice/files/scan.pdf',
			456,
			'produced-etag',
			'google',
			'google.cloud.vision_v1',
			'google-cloud-vision',
			'3.16.0',
			'google-model',
			'produced-sha',
			1790000000,
			null,
			false,
			'0.5',
			'source-input-sha',
			'2026-12-01T00:00:00Z',
		);

		self::assertSame('produced-sha', $row['settled_sha256'], 'settle wrote the hash');
		self::assertSame('skip_ocred_by_ocrflow', $row['reason'], 'settle wrote the reason');

		// The worker's `result` then closes the source job (old etag, source hash).
		$job = Job::fromRow([
			'id' => 9,
			'path' => '/alice/files/scan.pdf',
			'file_id' => 7,
			'status' => 'claimed',
			'etag' => 'source-etag',
			'size' => 123,
			'engine' => 'google',
			'claim_token' => 'w',
			'pages' => null,
			'chars' => null,
			'error' => null,
			'claimed_at' => 1,
			'reason' => null,
			'retryable' => null,
			'finished_at' => null,
			'reason_code' => null,
			'attempts' => 1,
			'created_at' => 1,
			'source_sha256' => 'source-sha',
		]);
		$job->setRunEtag('source-etag');
		$ledger->recordFile($job, 'done', ['stamp_version' => '0.5']);

		self::assertSame('produced-etag', $row['etag'], 'the produced version keeps its etag');
		self::assertSame('produced-sha', $row['settled_sha256'], 'the produced bytes keep their hash');
		self::assertFalse($row['settled_under_lock'], 'the produced file was not settled under the source lock');
		self::assertSame(1790000000, $row['mtime'], 'the produced file keeps its mtime');
		self::assertSame('0.5', $row['stamp_version'], 'the produced stamp version survives');
		self::assertSame('source-input-sha', $row['stamp_input_sha256'], 'the stamp input hash survives');
		self::assertSame('2026-12-01T00:00:00Z', $row['stamp_produced_at'], 'the stamp timestamp survives');
		self::assertSame('google', $row['engine'], 'engine facts survive');
		self::assertSame('google.cloud.vision_v1', $row['engine_api'], 'engine api survives');
		self::assertSame('google-cloud-vision', $row['engine_runtime_name'], 'engine runtime name survives');
		self::assertSame('3.16.0', $row['engine_runtime_version'], 'engine runtime version survives');
		self::assertSame('google-model', $row['engine_model'], 'engine model survives');
	}
}
