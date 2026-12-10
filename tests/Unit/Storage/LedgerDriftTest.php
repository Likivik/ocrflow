<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Storage;

use OCA\OcrFlow\Storage\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * The audit must distinguish a disagreement from an intended relabel.
 *
 * A produced PDF is written by us and later skipped by OCR, so its ledger
 * reason (`skip_produced_by_ocrflow`) and its latest job reason
 * (`skip_ocred_by_ocrflow`) differ by design. Reporting all 595 of those as
 * drift made the audit useless. Everything else is still drift.
 */
class LedgerDriftTest extends TestCase
{
	public function testAgreeingRowsAreNotDrift(): void
	{
		self::assertSame('agree', Ledger::classifyDrift(
			['status' => 'skipped', 'reason' => 'skip_text_native'],
			['status' => 'skipped', 'reason' => 'skip_text_native'],
		));
	}

	public function testAProducedRowWhoseJobSaysOcredIsAnIntendedRelabel(): void
	{
		self::assertSame('produced_relabel', Ledger::classifyDrift(
			['status' => 'skipped', 'reason' => 'skip_produced_by_ocrflow'],
			['status' => 'skipped', 'reason' => 'skip_ocred_by_ocrflow'],
		));
	}

	public function testTheRelabelNeedsBothSidesToBeSkips(): void
	{
		self::assertSame('drift', Ledger::classifyDrift(
			['status' => 'error', 'reason' => 'skip_produced_by_ocrflow'],
			['status' => 'skipped', 'reason' => 'skip_ocred_by_ocrflow'],
		));
	}

	public function testAnErrorLedgerAndADoneJobIsStillDrift(): void
	{
		self::assertSame('drift', Ledger::classifyDrift(
			['status' => 'done', 'reason' => 'error_app_answered_5xx'],
			['status' => 'done', 'reason' => null],
		));
	}

	public function testAMissingLedgerRowIsAlwaysDrift(): void
	{
		self::assertSame('drift', Ledger::classifyDrift(
			null,
			['status' => 'done', 'reason' => null],
		));
	}

	public function testAReasonDifferenceThatIsNotTheProducedRelabelIsDrift(): void
	{
		self::assertSame('drift', Ledger::classifyDrift(
			['status' => 'skipped', 'reason' => 'skip_text_native'],
			['status' => 'skipped', 'reason' => 'skip_ocred_by_ocrflow'],
		));
	}
}
