<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Controller;

use OCA\OcrFlow\Controller\StatusController;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Report\PanelReport;
use OCA\OcrFlow\Service\AccessGate;
use OCA\OcrFlow\Service\EnginePolicy;
use OCA\OcrFlow\Service\RetryPolicy;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Six blocks per FILE, and the rows that add up to each of them.
 *
 * The numbers below are the live ones measured on 2026-11-18, so a change in the
 * shape of the report breaks this test with the old truth visible in the diff.
 */
class StatusBlocksTest extends TestCase
{
	private function controller(array $report): StatusController
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('');

		$queue = $this->createMock(JobStore::class);
		$panelReport = $this->createMock(PanelReport::class);
		$panelReport->method('forUser')->willReturn($report);
		$queue->method('counts')->willReturn(['done' => 2657, 'skipped' => 1]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('likivik');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new StatusController(
			'ocrflow',
			$this->createMock(IRequest::class),
			$this->createMock(\OCA\OcrFlow\Storage\JobStore::class),
			$this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class),
			$this->createMock(IJobList::class),
			$session,
			new AccessGate($config, $this->createMock(IGroupManager::class)),
			new EnginePolicy($config),
			$panelReport,
			new \OCA\OcrFlow\Tests\Unit\Storage\StoreJournal($this->createMock(\OCP\IDBConnection::class), 2000),
			new \OCA\OcrFlow\Service\SpendPolicy(null),
			new RetryPolicy(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function liveReport(): array
	{
		return [
			'total' => 7112,
			'never_processed' => 30,
			'empty' => 5,
			'unreadable_format' => 2,
			'queue' => ['queued' => 0, 'claimed' => 0],
			'by_code' => [
				'' => 2035,
				'skip_ocred_by_ocrflow' => 607,
				'skip_ocred_by_ocrflow_found_nothing' => 15,
				'skip_text_native' => 2512,
				'skip_classifier_says_photo' => 1908,
				'error_file_broken' => 5,
			],
			'read_by_engine' => [
				['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 1630],
				['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 1012],
			],
			'no_text_by_engine' => [
				['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 15],
			],
			'gone' => 0,
		];
	}

	public function testTwoModelsOfOneProviderGetDistinctRowKeys(): void
	{
		$report = $this->liveReport();
		$report['read_by_engine'] = [
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M3', 'count' => 2],
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M2', 'count' => 1],
		];
		$report['no_text_by_engine'] = [];

		$rows = $this->controller($report)->index()->getData()['blocks'][2]['rows'];

		$this->assertCount(2, $rows);
		$this->assertNotSame($rows[0]['key'], $rows[1]['key']);
	}

	public function testReadRowShowsApiAndModel(): void
	{
		$report = $this->liveReport();
		$report['read_by_engine'] = [[
			'engine' => 'minimax',
			'engine_api' => 'minimax-chat-completions',
			'engine_runtime_name' => null,
			'engine_runtime_version' => null,
			'engine_model' => 'MiniMax-M3',
			'count' => 2,
		]];
		$report['no_text_by_engine'] = [];

		$rows = $this->controller($report)->index()->getData()['blocks'][2]['rows'];

		$this->assertSame('MiniMax · minimax-chat-completions · MiniMax-M3', $rows[0]['label']);
		$this->assertSame('Versions: not recorded (2)', $rows[0]['title']);
	}

	public function testTwoApisOfOneProviderGetDistinctRowKeys(): void
	{
		$report = $this->liveReport();
		$report['read_by_engine'] = [
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v2', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 1],
		];
		$report['no_text_by_engine'] = [];

		$rows = $this->controller($report)->index()->getData()['blocks'][2]['rows'];

		$this->assertCount(2, $rows);
		$this->assertNotSame($rows[0]['key'], $rows[1]['key']);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision', $rows[0]['label']);
		$this->assertSame('Google · google.cloud.vision_v2 · google-cloud-vision', $rows[1]['label']);
	}

	public function testAbsentFactsAreNotPlaceheld(): void
	{
		$read = $this->controller($this->liveReport())->index()->getData()['blocks'][2];

		foreach ($read['rows'] as $row) {
			$this->assertStringNotContainsString('version not recorded', $row['label']);
		}
	}

	public function testTheSixBlocksComeInPanelOrder(): void
	{
		$blocks = $this->controller($this->liveReport())->index()->getData()['blocks'];

		$this->assertSame(
			['not_processed', 'queue', 'read', 'born_digital', 'image', 'error'],
			array_column($blocks, 'id'),
		);
		$this->assertSame('Not processed yet', $blocks[0]['label']);
	}

	public function testNotProcessedIsAFactAboutTheDisk(): void
	{
		$blocks = $this->controller($this->liveReport())->index()->getData()['blocks'];

		$this->assertSame(30, $blocks[0]['count'], 'no code can produce this number');
		$this->assertSame([], $blocks[0]['rows']);
	}

	public function testTheQueueRowsSayProcessedNotRead(): void
	{
		// The panel is about files being processed, so the queue speaks that
		// language; "read" was left over from the first cut of this report.
		$queue = $this->controller($this->liveReport())->index()->getData()['blocks'][1];

		$this->assertSame(
			['Waiting to be processed', 'Being processed right now'],
			array_column($queue['rows'], 'label'),
		);
	}

	public function testTheReadBlockCountsFilesAndItsRowsSumToIt(): void
	{
		$read = $this->controller($this->liveReport())->index()->getData()['blocks'][2];

		// 2035 read with a stored result + 607 whose result was purged but whose
		// stamp is ours + 15 read with no text = 2,657 files, each counted once.
		$this->assertSame(2657, $read['count']);
		$this->assertSame(2657, array_sum(array_column($read['rows'], 'count')));
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision', $read['rows'][0]['label']);
		$this->assertSame(2642, $read['rows'][0]['count']);
		$this->assertSame('Google, no text to transcribe', $read['rows'][1]['label'], 'the row names the reader, not us');
		$this->assertSame(15, $read['rows'][1]['count']);
	}

	public function testVersionsCollapseAndNoTextCarriesTheSameDetail(): void
	{
		$report = $this->liveReport();
		$report['read_by_engine'] = [
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2289],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 357],
		];
		$report['no_text_by_engine'] = [
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 8],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 3],
		];

		$read = $this->controller($report)->index()->getData()['blocks'][2];

		$this->assertSame(2657, $read['count']);
		$this->assertCount(2, $read['rows']);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision', $read['rows'][0]['label']);
		$this->assertSame(2646, $read['rows'][0]['count']);
		$this->assertSame('Versions: 3.16.0 (2289), 3.15.0 (357)', $read['rows'][0]['title']);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision, no text to transcribe', $read['rows'][1]['label']);
		$this->assertSame(11, $read['rows'][1]['count']);
		$this->assertSame('Versions: 3.16.0 (8), 3.15.0 (3)', $read['rows'][1]['title']);
	}

	public function testAnUnknownVersionIsNotFlaggedAsBelowBar(): void
	{
		$read = $this->controller($this->liveReport())->index()->getData()['blocks'][2];

		$this->assertCount(2, $read['rows']);
		$this->assertFalse($read['rows'][0]['below_bar'], '3.16.0 meets the default bar; an unrecorded version is unknown, not bad');
	}

	public function testTheErrorBlockIsLabelledWithTheAppsOwnSentence(): void
	{
		$error = $this->controller($this->liveReport())->index()->getData()['blocks'][5];

		$this->assertSame('Damaged file', $error['rows'][0]['label']);
	}

	public function testBornDigitalAndImageAreCountedButHaveNoRows(): void
	{
		$blocks = $this->controller($this->liveReport())->index()->getData()['blocks'];

		$this->assertSame(2512, $blocks[3]['count']);
		$this->assertSame([], $blocks[3]['rows'], 'a fact about the file has no causes to list');
		$this->assertSame(1908, $blocks[4]['count']);
	}

	public function testErrorsCountEverythingWeCannotReadIncludingWhatNeverEntered(): void
	{
		// The user's question was "Can't read 5 — and then two files outside the
		// set in a footnote". All of it is the same sentence to them: these
		// files cannot be read, and they are the ones who can fix it.
		$error = $this->controller($this->liveReport())->index()->getData()['blocks'][5];

		$this->assertSame(12, $error['count'], '5 damaged + 5 empty + 2 unsupported');
		$this->assertSame(12, array_sum(array_column($error['rows'], 'count')), 'the rows add up to the block');
		$this->assertSame(
			['Damaged file', 'Empty file', 'Format we do not read'],
			array_column($error['rows'], 'label'),
		);
	}

	public function testThereIsNoFootnoteLeftToExplainAwayTheMissingTwo(): void
	{
		$data = $this->controller($this->liveReport())->index()->getData();

		$this->assertArrayNotHasKey('footnote', $data, 'the footnote moved into Errors');
	}

	public function testTheReadBlockSaysWhoReadTheFiles(): void
	{
		// "OCRed by us" named the app; the owner's question is which engine
		// read their document.
		$blocks = $this->controller($this->liveReport())->index()->getData()['blocks'];

		$this->assertSame('OCRed by OcrFlow', $blocks[2]['label']);
	}
}
