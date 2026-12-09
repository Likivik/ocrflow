<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Migration;

use OCA\OcrFlow\Migration\Version001022Date20261208073000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The produced-backfill is a narrow correction, not a rewrite.
 *
 * It may touch only a produced PDF that is still live, has a sibling source
 * with the full facts, and still carries the old generic verdict. It copies
 * the five facts and never the source's stamp.
 */
class ProducedBackfillTest extends TestCase
{
	public function testTheMigrationCopiesTheSourceFactsAndKeepsTheStamp(): void
	{
		$sql = '';
		$connection = $this->createMock(IDBConnection::class);
		$connection->expects($this->once())
			->method('executeStatement')
			->willReturnCallback(static function (string $statement) use (&$sql): int {
				$sql = $statement;
				return 1;
			});

		(new Version001022Date20261208073000($connection))->postSchemaChange(
			$this->createMock(IOutput::class),
			static fn (): ?ISchemaWrapper => null,
			[],
		);

		$this->assertStringContainsString("SET \"reason\" = 'skip_produced_by_ocrflow'", $sql);
		foreach (['engine', 'engine_api', 'engine_runtime_name', 'engine_runtime_version', 'engine_model'] as $fact) {
			$this->assertStringContainsString('"' . $fact . '" = source."' . $fact . '"', $sql);
		}
		$this->assertStringContainsString('produced."reason" = \'skip_ocred_by_ocrflow\'', $sql);
		$this->assertStringContainsString('produced."path" LIKE \'/%/files/%.pdf\'', $sql);
		$this->assertStringContainsString('source."path" = regexp_replace(produced."path", \'\\.pdf$\', \'.jpg\')', $sql);
		$this->assertStringContainsString('*PREFIX*filecache', $sql);
		$this->assertStringNotContainsString('"stamp_version" =', $sql, 'the writer stamp is the produced row\'s own');
	}
}
