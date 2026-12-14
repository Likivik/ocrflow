<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Command;

use OCA\OcrFlow\Command\LedgerCheck;
use OCA\OcrFlow\Storage\Ledger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The report reads the ledger, so the ledger must be checked.
 *
 * The command is an audit, not a repair: it reports and exits non-zero. A
 * repair that guesses is how a ledger stops being evidence.
 */
class LedgerCheckTest extends TestCase
{
	private function tester(array $drift, array $ledgerErrorCodes = []): CommandTester
	{
		$queue = $this->createMock(Ledger::class);
		$queue->method('ledgerDrift')->willReturn(['total' => count($drift), 'rows' => $drift]);
		$queue->method('errorCodesInLedger')->willReturn($ledgerErrorCodes);

		return new CommandTester(new LedgerCheck($queue));
	}

	public function testAnAgreeingLedgerExitsZero(): void
	{
		$tester = $this->tester([]);

		$status = $tester->execute([]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertStringContainsString('agrees with the job rows', $tester->getDisplay());
	}

	public function testADisagreementIsPrintedAndFails(): void
	{
		$tester = $this->tester([[
			'file_id' => 4242,
			'ledger_status' => 'skipped',
			'ledger_reason' => 'skip_text_native',
			'job_status' => 'done',
			'job_reason' => null,
		]]);

		$status = $tester->execute([]);
		$display = $tester->getDisplay();

		$this->assertSame(Command::FAILURE, $status);
		$this->assertStringContainsString('file 4242', $display);
		$this->assertStringContainsString('ledger skipped (skip_text_native)', $display);
		$this->assertStringContainsString('Nothing was changed', $display);
	}

	public function testOnlyProducedRelabelsAreQuietAndExitZero(): void
	{
		$queue = $this->createMock(Ledger::class);
		$queue->method('ledgerDrift')->willReturn([
			'total' => 0,
			'produced_relabel' => 595,
			'rows' => [],
		]);
		$queue->method('errorCodesInLedger')->willReturn([]);

		$tester = new CommandTester(new LedgerCheck($queue));
		$status = $tester->execute([]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertStringContainsString('drift=0', $tester->getDisplay());
		$this->assertStringContainsString('produced_relabel=595', $tester->getDisplay());
	}

	public function testARealDriftStillFailsEvenWithRelabels(): void
	{
		$queue = $this->createMock(Ledger::class);
		$queue->method('ledgerDrift')->willReturn([
			'total' => 1,
			'produced_relabel' => 595,
			'rows' => [[
				'file_id' => 19312,
				'ledger_status' => 'done',
				'ledger_reason' => 'error_app_answered_5xx',
				'job_status' => 'done',
				'job_reason' => null,
			]],
		]);
		$queue->method('errorCodesInLedger')->willReturn(['error_app_answered_5xx' => 1]);

		$tester = new CommandTester(new LedgerCheck($queue));

		$this->assertSame(Command::FAILURE, $tester->execute([]));
		$this->assertStringContainsString('drift=1', $tester->getDisplay());
		$this->assertStringContainsString('produced_relabel=595', $tester->getDisplay());
	}

	public function testTheCountIsTheDriftFoundNotTheRowsPrinted(): void
	{
		// A truncated audit that says "0 disagreements" because it only looked
		// at the first page is the failure mode this guards against.
		$queue = $this->createMock(Ledger::class);
		$queue->method('ledgerDrift')->willReturn([
			'total' => 353,
			'rows' => [[
				'file_id' => 1,
				'ledger_status' => 'skipped',
				'ledger_reason' => 'mobilenet',
				'job_status' => 'skipped',
				'job_reason' => 'skip_classifier_says_photo',
			]],
		]);
		$queue->method('errorCodesInLedger')->willReturn([]);

		$tester = new CommandTester(new LedgerCheck($queue));

		$this->assertSame(Command::FAILURE, $tester->execute([]));
		$this->assertStringContainsString('353 file(s)', $tester->getDisplay());
		$this->assertStringContainsString('showing 1', $tester->getDisplay());
	}

	public function testAMissingLedgerRowIsItsOwnKindOfDrift(): void
	{
		// A file settled in the job table with no ledger row at all is worse
		// than a wrong value: the report cannot see the file at all.
		$tester = $this->tester([[
			'file_id' => 7,
			'ledger_status' => '(no ledger row)',
			'ledger_reason' => null,
			'job_status' => 'done',
			'job_reason' => null,
		]]);

		$this->assertSame(Command::FAILURE, $tester->execute([]));
		$this->assertStringContainsString('(no ledger row)', $tester->getDisplay());
	}

	public function testAnErrorCodeOutsideTheWorklistFails(): void
	{
		// The attention header and the error card are one number only when
		// every error code the ledger holds sits inside the worklist
		// (needs_fix, wait or redo). A code with any other verdict is counted
		// in the card and absent from the list the header promises: the panel
		// would show two different attention numbers and say nothing.
		$tester = $this->tester([], ['error_provider_unsupported_file' => 4]);

		$status = $tester->execute([]);
		$display = $tester->getDisplay();

		$this->assertSame(Command::FAILURE, $status);
		$this->assertStringContainsString('attention mismatch', $display);
		$this->assertStringContainsString('error_provider_unsupported_file', $display);
		$this->assertStringContainsString('4 file(s)', $display);
		$this->assertStringContainsString('Nothing was changed', $display);
	}

	public function testEveryLedgerErrorCodeWorklistVisibleExitsZero(): void
	{
		// needs_fix and wait are actionable, redo lives in the worklist too:
		// all three are visible under the attention header.
		$tester = $this->tester([], [
			'error_worker_died' => 2,
			'error_app_answered_5xx' => 69,
		]);

		$status = $tester->execute([]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertStringNotContainsString('attention mismatch', $tester->getDisplay());
	}
}
