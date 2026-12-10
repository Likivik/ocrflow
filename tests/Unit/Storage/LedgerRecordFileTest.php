<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Storage\Ledger;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * A done job is the truth about the file, and a done file has no error reason.
 *
 * File 19312 carried `status=done` and `reason=error_app_answered_5xx` because
 * the result payload still named the previous failure. The ledger must not let
 * a success inherit that reason: the panel reads the reason, not the status.
 */
class LedgerRecordFileTest extends TestCase
{
	private function job(): Job
	{
		return Job::fromRow([
			'id' => 10449,
			'path' => '/likivik/files/ocrflow-bomb-test/8122549_13_01-1932_-_1.jpg',
			'file_id' => 19312,
			'status' => 'done',
			'etag' => 'e1',
			'size' => 123,
			'engine' => 'google',
			'claim_token' => null,
			'pages' => 1,
			'chars' => 266,
			'error' => null,
			'claimed_at' => null,
			'reason' => null,
			'retryable' => null,
			'finished_at' => 1796684847,
			'reason_code' => null,
			'attempts' => 5,
			'created_at' => 1796617453,
		]);
	}

	public function testADoneResultDropsThePreviousErrorCode(): void
	{
		$ledger = $this->getMockBuilder(Ledger::class)
			->setConstructorArgs([$this->createMock(IDBConnection::class), new RetryPolicy()])
			->onlyMethods(['writeLedger'])
			->getMock();

		$captured = null;
		$ledger->expects($this->once())
			->method('writeLedger')
			->willReturnCallback(static function (...$args) use (&$captured): void {
				$captured = $args;
			});

		$ledger->recordFile($this->job(), 'done', [
			'reason_code' => 'error_app_answered_5xx',
			'chars' => 266,
		]);

		self::assertSame('done', $captured[4], 'the status follows the job');
		self::assertNull($captured[5], 'a done file must not keep the old error reason');
	}
}
