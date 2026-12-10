<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Service;

use OCA\OcrFlow\Command\BackfillProduced;
use OCA\OcrFlow\Service\ProducedBackfill;
use OCP\DB\IResult;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ProducedBackfillTest extends TestCase
{
	public function testThePredicateRequiresACompletedImageJobAndAMissingSource(): void
	{
		$sql = ProducedBackfill::sql();

		self::assertStringContainsString("j.status = 'done'", $sql);
		self::assertStringContainsString("j.path ~* '\\.(jpe?g|png|tiff?|webp|heic)$'", $sql);
		self::assertStringContainsString('regexp_replace(j.path', $sql);
		self::assertStringContainsString('NOT EXISTS', $sql);
		self::assertStringContainsString("f.reason = 'skip_ocred_by_ocrflow'", $sql);
		self::assertStringContainsString('INNER JOIN *PREFIX*filecache', $sql);
		self::assertStringContainsString("f.path LIKE '/%/files/%.pdf'", $sql);
	}

	public function testCountReportsMatchedLiveAndDead(): void
	{
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn(['matched' => 595, 'live' => 592]);

		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('executeQuery')->willReturn($result);

		self::assertSame(
			['matched' => 595, 'live' => 592, 'dead' => 3],
			(new ProducedBackfill($db))->count(),
		);
	}

	public function testExecuteWritesTheRelabelStatement(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())
			->method('executeStatement')
			->with(self::stringContains("SET reason = 'skip_produced_by_ocrflow'"))
			->willReturn(592);

		self::assertSame(592, (new ProducedBackfill($db))->execute());
	}

	public function testCommandRefusesUnexpectedCountsWithoutForce(): void
	{
		$backfill = $this->createMock(ProducedBackfill::class);
		$backfill->method('count')->willReturn(['matched' => 596, 'live' => 592, 'dead' => 4]);
		$backfill->expects(self::never())->method('execute');

		$tester = new CommandTester(new BackfillProduced($backfill));
		self::assertSame(2, $tester->execute(['--execute' => true]));
		self::assertStringContainsString('refusing to write', $tester->getDisplay());
	}

	public function testCommandIsADryRunByDefault(): void
	{
		$backfill = $this->createMock(ProducedBackfill::class);
		$backfill->method('count')->willReturn(['matched' => 595, 'live' => 592, 'dead' => 3]);
		$backfill->expects(self::never())->method('execute');

		$tester = new CommandTester(new BackfillProduced($backfill));
		self::assertSame(0, $tester->execute([]));
		self::assertStringContainsString('dry run, nothing written', $tester->getDisplay());
	}

	public function testCommandReportsTheWrittenRows(): void
	{
		$backfill = $this->createMock(ProducedBackfill::class);
		$backfill->method('count')->willReturn(['matched' => 595, 'live' => 592, 'dead' => 3]);
		$backfill->expects(self::once())->method('execute')->willReturn(592);

		$tester = new CommandTester(new BackfillProduced($backfill));
		self::assertSame(0, $tester->execute(['--execute' => true]));
		self::assertStringContainsString('592 rows relabelled; 3 dead skipped', $tester->getDisplay());
	}
}
