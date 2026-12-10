<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Command;

use OCA\OcrFlow\Command\LedgerRepair;
use OCA\OcrFlow\Storage\Ledger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The repair is a separate, guarded command: the audit stays read-only.
 *
 * A dry run must print the row and touch nothing. `--apply` must clear only
 * the exact row it inspected, through the ledger's expected-reason guard.
 */
class LedgerRepairTest extends TestCase
{
	private function row(): array
	{
		return [
			'file_id' => 19312,
			'path' => '/likivik/files/ocrflow-bomb-test/8122549_13_01-1932_-_1.jpg',
			'ledger_reason' => 'error_app_answered_5xx',
			'job_id' => 10449,
			'chars' => 266,
		];
	}

	public function testADryRunPrintsTheCandidateAndTouchesNothing(): void
	{
		$ledger = $this->createMock(Ledger::class);
		$ledger->method('staleErrorCandidates')->with(19312)->willReturn([$this->row()]);
		$ledger->expects($this->never())->method('clearStaleError');

		$tester = new CommandTester(new LedgerRepair($ledger));
		$status = $tester->execute(['--file' => '19312']);

		self::assertSame(Command::SUCCESS, $status);
		self::assertStringContainsString('file 19312', $tester->getDisplay());
		self::assertStringContainsString('error_app_answered_5xx', $tester->getDisplay());
		self::assertStringContainsString('dry run', $tester->getDisplay());
	}

	public function testApplyClearsTheExactRowItInspected(): void
	{
		$ledger = $this->createMock(Ledger::class);
		$ledger->method('staleErrorCandidates')->with(19312)->willReturn([$this->row()]);
		$ledger->expects($this->once())
			->method('clearStaleError')
			->with(19312, 'error_app_answered_5xx')
			->willReturn(1);

		$tester = new CommandTester(new LedgerRepair($ledger));
		$status = $tester->execute(['--file' => '19312', '--apply' => true]);

		self::assertSame(Command::SUCCESS, $status);
		self::assertStringContainsString('cleared 1', $tester->getDisplay());
	}

	public function testNoCandidatesIsSuccess(): void
	{
		$ledger = $this->createMock(Ledger::class);
		$ledger->method('staleErrorCandidates')->willReturn([]);

		$tester = new CommandTester(new LedgerRepair($ledger));

		self::assertSame(Command::SUCCESS, $tester->execute([]));
		self::assertStringContainsString('no stale error', $tester->getDisplay());
	}
}
