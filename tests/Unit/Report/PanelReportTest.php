<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Report;

use OCA\OcrFlow\Report\PanelReport;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The arithmetic of the panel report, without a database.
 *
 * The report's numbers have been wrong twice, both times in the arithmetic
 * rather than in the query: a ghost file counted as settled, and a queue that
 * counted files twice. Those are decisions about sets, so they can be tested as
 * sets.
 */
class PanelReportTest extends TestCase
{
	/**
	 * @param list<array{status?: string, reason: ?string, engine: ?string, engine_api?: ?string, engine_runtime_name?: ?string, engine_runtime_version?: ?string, engine_model?: ?string, count: int}> $settled
	 * @return array<string, mixed>
	 */
	private function report(int $total, array $settled, int $queued = 0, int $claimed = 0, int $empty = 0, int $unreadable = 0): array
	{
		return PanelReport::assemble($total, $empty, $unreadable, ['queued' => $queued, 'claimed' => $claimed], $settled);
	}

	public function testAGhostIsNotSettled(): void
	{
		$report = $this->report(10, [
			['reason' => PanelReport::GHOST_REASON, 'engine' => null, 'engine_runtime_version' => null, 'count' => 2],
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 5],
		]);

		$this->assertSame(5, $report['never_processed'], 'the two ghosts are unprocessed, not read');
		$this->assertArrayNotHasKey(PanelReport::GHOST_REASON, $report['by_code'], 'a ghost gets no row of its own');
	}

	public function testLiveFilesAreSubtractedOnceEach(): void
	{
		$report = $this->report(
			10,
			[['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 3]],
			queued: 2,
			claimed: 1,
		);

		$this->assertSame(3, $report['queue']['queued'] + $report['queue']['claimed']);
		$this->assertSame(4, $report['never_processed'], '10 − 3 settled − 3 live');
	}

	public function testNeverProcessedIsNeverNegative(): void
	{
		// A database mid-deploy can briefly describe more settled files than the
		// disk admits. A negative count in the panel is worse than a zero.
		$report = $this->report(
			2,
			[['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 3]],
			claimed: 1,
		);

		$this->assertSame(0, $report['never_processed']);
	}

	public function testTheBlocksAccountForTheWholeDisk(): void
	{
		$report = $this->report(
			100,
			[
				['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 40],
				['reason' => 'skip_born_digital', 'engine' => null, 'engine_runtime_version' => null, 'count' => 30],
				['reason' => 'error_worker_format_unreadable', 'engine' => null, 'engine_runtime_version' => null, 'count' => 5],
			],
			queued: 7,
			claimed: 3,
			empty: 4,
			unreadable: 2,
		);

		$settledRows = array_sum($report['by_code']);

		$this->assertSame(75, $settledRows, 'the by_code rows sum to the settled files');
		$this->assertSame(
			$report['total'],
			$settledRows + $report['queue']['queued'] + $report['queue']['claimed'] + $report['never_processed'],
			'every processable file is settled, live, or unprocessed — and counted once',
		);
		$this->assertSame(4, $report['empty'], 'empty is outside the processable set, and says so');
		$this->assertSame(2, $report['unreadable_format'], 'so is unreadable');
	}

	public function testProducedFilesAreTheirOwnGroup(): void
	{
		$report = $this->report(10, [
			['reason' => 'skip_ocred_by_ocrflow', 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 2],
			['reason' => 'skip_produced_by_ocrflow', 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 1],
		]);

		$this->assertSame(2, array_sum(array_column($report['read_by_engine'], 'count')), 'a produced PDF is not a read');
		$this->assertSame([[
			'engine' => 'google',
			'engine_api' => null,
			'engine_runtime_name' => null,
			'engine_runtime_version' => '3.16.0',
			'engine_model' => null,
			'count' => 1,
		]], $report['produced_by_engine']);
	}

	public function testReadRowsAreSplitByEngineAndVersionLargestFirst(): void
	{
		$report = $this->report(10, [
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 2],
			['reason' => 'skip_ocred_by_ocrflow', 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 5],
			['reason' => 'skip_ocred_by_ocrflow', 'engine' => 'google', 'engine_runtime_version' => null, 'count' => 1],
		]);

		$this->assertSame([
			['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 7],
			['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 1],
		], $report['read_by_engine'], 'a read is a read whether or not a code was recorded, and version not recorded is its own row');
	}

	public function testReadRowsCarryAllFiveFacts(): void
	{
		$report = $this->report(10, [[
			'reason' => null,
			'engine' => 'google',
			'engine_api' => 'google.cloud.vision_v1',
			'engine_runtime_name' => 'google-cloud-vision',
			'engine_runtime_version' => '3.16.0',
			'engine_model' => null,
			'count' => 4,
		]]);

		$this->assertSame([[
			'engine' => 'google',
			'engine_api' => 'google.cloud.vision_v1',
			'engine_runtime_name' => 'google-cloud-vision',
			'engine_runtime_version' => '3.16.0',
			'engine_model' => null,
			'count' => 4,
		]], $report['read_by_engine']);
	}

	public function testTwoApisOfOneProviderAreTwoRows(): void
	{
		$report = $this->report(10, [
			['reason' => null, 'engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['reason' => null, 'engine' => 'google', 'engine_api' => 'google.cloud.vision_v2', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 1],
		]);

		$this->assertSame([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v2', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 1],
		], $report['read_by_engine'], 'the API is part of the provenance, not a detail under the provider');
	}

	public function testMissingFactsStayNull(): void
	{
		$report = $this->report(10, [[
			'reason' => null,
			'engine' => 'google',
			'engine_runtime_version' => '3.16.0',
			'count' => 1,
		]]);

		$this->assertSame([[
			'engine' => 'google',
			'engine_api' => null,
			'engine_runtime_name' => null,
			'engine_runtime_version' => '3.16.0',
			'engine_model' => null,
			'count' => 1,
		]], $report['read_by_engine']);
	}

	public function testTwoModelsOfOneProviderAreTwoRows(): void
	{
		$report = $this->report(10, [
			['reason' => null, 'engine' => 'minimax', 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M3', 'count' => 2],
			['reason' => null, 'engine' => 'minimax', 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M2', 'count' => 1],
		]);

		$this->assertSame([
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M3', 'count' => 2],
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M2', 'count' => 1],
		], $report['read_by_engine'], 'the model is part of the provenance, not a detail under the provider');
	}

	public function testNoTextRowsKeepEveryRecordedFact(): void
	{
		$report = $this->report(10, [
			['reason' => 'skip_ocred_by_ocrflow_found_nothing', 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'count' => 2],
			['reason' => 'skip_ocred_by_ocrflow_found_nothing', 'engine' => 'google', 'engine_runtime_version' => '3.15.0', 'count' => 3],
		]);

		$this->assertSame([
			['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 3],
			['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
		], $report['no_text_by_engine'], 'the raw report keeps every fact; the panel collapses versions later');
		$this->assertSame([], $report['read_by_engine'], 'no text is its own outcome, not a read');
	}

	public function testAStaleJobReferenceStaysVisible(): void
	{
		// `error_worker_job_reference_stale` means the row lost its job, not
		// that the file is fine. It stays an error the owner can see.
		$report = $this->report(10, [
			['reason' => 'error_worker_job_reference_stale', 'engine' => null, 'engine_runtime_version' => null, 'count' => 1],
		]);

		$this->assertSame(1, $report['by_code']['error_worker_job_reference_stale'] ?? 0);
		$this->assertSame(9, $report['never_processed']);
	}

	public function testAnErrorWithNoReasonIsNotARead(): void
	{
		$report = $this->report(10, [[
			'status' => 'error',
			'reason' => null,
			'engine' => null,
			'count' => 1,
		]]);

		$this->assertSame([], $report['read_by_engine'], 'an error is never a read');
		$this->assertSame(1, $report['by_code']['error_worker_unclassified'] ?? 0, 'the row is an unclassified error');
		$this->assertSame(9, $report['never_processed'], 'the file was attempted, so it is not unprocessed');
	}

	public function testAReasonlessDoneRowAndAReasonlessErrorDoNotShareAGroup(): void
	{
		$report = $this->report(10, [
			['status' => 'done', 'reason' => null, 'engine' => 'tesseract', 'count' => 2],
			['status' => 'error', 'reason' => null, 'engine' => 'tesseract', 'count' => 1],
		]);

		$this->assertSame(2, $report['by_code'][''] ?? 0, 'two done rows with no reason are reads');
		$this->assertSame(1, $report['by_code']['error_worker_unclassified'] ?? 0, 'the error stays separate');
		$this->assertSame(2, $report['read_by_engine'][0]['count'], 'only the done rows reach the read split');
	}

	public function testTheFolderGroupingUsesTheFileDirectoryNotTheUsersRoot(): void
	{
		$report = $this->report(3, [
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'path' => 'alice/files/Work/a.pdf', 'count' => 1],
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'path' => 'alice/files/Work/b.pdf', 'count' => 1],
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'path' => 'alice/files/a.pdf', 'count' => 1],
		]);

		self::assertSame([
			['folder' => 'Work', 'code' => null, 'count' => 2],
			['folder' => '(root)', 'code' => null, 'count' => 1],
		], $report['by_folder']);
	}

	public function testTheEngineGroupingKeepsOneRowPerProvenanceAndCode(): void
	{
		$report = $this->report(3, [
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'path' => 'alice/files/a.pdf', 'count' => 1],
			['reason' => null, 'engine' => 'google', 'engine_runtime_version' => '3.16.0', 'path' => 'alice/files/b.pdf', 'count' => 1],
			['reason' => 'skip_text_native', 'engine' => null, 'engine_runtime_version' => null, 'path' => 'alice/files/c.pdf', 'count' => 1],
		]);

		self::assertSame(3, array_sum(array_column($report['by_engine'], 'count')));
		self::assertCount(2, $report['by_engine']);
	}
}
