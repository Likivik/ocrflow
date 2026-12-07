<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Migration;

use OCA\OcrFlow\Migration\Version001021Date20261207180000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The backfill repairs the two tables that can hold a relative path.
 *
 * `Batch` stored filecache's `files/...` shape into both the job and the
 * ledger. The migration must prefix both with the owning home storage, and it
 * must only touch rows that still have the relative shape so a second run is
 * harmless.
 */
class PathBackfillTest extends TestCase
{
	public function testTheMigrationRewritesBothPathColumns(): void
	{
		$sql = [];
		$connection = $this->createMock(IDBConnection::class);
		$connection->expects($this->exactly(2))
			->method('executeStatement')
			->willReturnCallback(static function (string $statement) use (&$sql): int {
				$sql[] = $statement;
				return 3;
			});

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())
			->method('info')
			->with('ocrflow: 3 job path(s) and 3 ledger path(s) made absolute');

		(new Version001021Date20261207180000($connection))->postSchemaChange(
			$output,
			static fn (): ?ISchemaWrapper => null,
			[],
		);

		$this->assertCount(2, $sql);
		$this->assertStringContainsString('"*PREFIX*ocrflow_jobs"', $sql[0]);
		$this->assertStringContainsString('"*PREFIX*ocrflow_files"', $sql[1]);
		foreach ($sql as $statement) {
			$this->assertStringContainsString('"path" LIKE \'files/%\'', $statement);
			$this->assertStringContainsString('s.id LIKE \'home::%\'', $statement);
			$this->assertStringContainsString('substr(s.id, 7)', $statement);
		}
	}
}
