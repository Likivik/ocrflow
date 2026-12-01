<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Service;

use OCA\OcrFlow\AppInfo\Application;
use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\FileExchange;
use OCA\OcrFlow\Service\PdfPageCount;
use OCP\IConfig;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * [unit] The one line we trust from `pdfinfo`.
 *
 * The process runner is exercised against real files in the integration
 * test; this test pins the parser, which is where a malformed or missing
 * page line turns into a wrong reservation.
 */
class PdfPageCountTest extends TestCase
{
	public function testParsesPagesLine(): void
	{
		$output = "Title: x\nPages:           8\nEncrypted:       no\n";

		self::assertSame(8, PdfPageCount::parse($output));
	}

	public function testRejectsMissingPageLine(): void
	{
		self::assertNull(PdfPageCount::parse("Title: x\n"));
	}

	public function testRejectsZeroPages(): void
	{
		self::assertNull(PdfPageCount::parse("Pages: 0\n"));
	}

	public function testRejectsNegativePages(): void
	{
		self::assertNull(PdfPageCount::parse("Pages: -2\n"));
	}

	public function testForJobCopiesThePdfAndRunsPdfInfo(): void
	{
		$path = tempnam(sys_get_temp_dir(), 'ocrflow-pagecount-');
		self::assertIsString($path);

		$handle = fopen('php://temp', 'r+');
		self::assertIsResource($handle);
		fwrite($handle, '%PDF-1.4');
		rewind($handle);

		$files = $this->createMock(FileExchange::class);
		$files->expects($this->once())->method('open')
			->with('u', 'doc.pdf')
			->willReturn(['name' => 'doc.pdf', 'mime' => 'application/pdf', 'handle' => $handle]);

		$temp = $this->createMock(ITempManager::class);
		$temp->expects($this->once())->method('getTemporaryFile')->with('.pdf')->willReturn($path);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'pdfinfo_path'
				? __DIR__ . '/fixtures/pdfinfo-three.sh'
				: $default,
		);

		$counter = new PdfPageCount($files, $temp, $config, $this->createMock(LoggerInterface::class));

		self::assertSame(3, $counter->forJob($this->job('/u/files/doc.pdf')));
		self::assertFileDoesNotExist($path);
	}

	public function testForJobTreatsAnImageAsOnePage(): void
	{
		$handle = fopen('php://temp', 'r+');
		self::assertIsResource($handle);

		$files = $this->createMock(FileExchange::class);
		$files->expects($this->once())->method('open')
			->with('u', 'scan.jpg')
			->willReturn(['name' => 'scan.jpg', 'mime' => 'image/jpeg', 'handle' => $handle]);

		$temp = $this->createMock(ITempManager::class);
		$temp->expects($this->never())->method('getTemporaryFile');

		$counter = new PdfPageCount(
			$files,
			$temp,
			$this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class),
		);

		self::assertSame(1, $counter->forJob($this->job('/u/files/scan.jpg')));
	}

	public function testForJobRejectsAPathOutsideFiles(): void
	{
		$files = $this->createMock(FileExchange::class);
		$files->expects($this->never())->method('open');

		$counter = new PdfPageCount(
			$files,
			$this->createMock(ITempManager::class),
			$this->createMock(IConfig::class),
			$this->createMock(LoggerInterface::class),
		);

		self::assertNull($counter->forJob($this->job('/u/other/doc.pdf')));
	}

	private function job(string $path): Job
	{
		return Job::fromRow([
			'id' => 7,
			'file_id' => 11,
			'path' => $path,
			'status' => 'queued',
			'reason' => null,
			'reason_code' => null,
			'retryable' => null,
			'engine' => 'google',
			'attempts' => 0,
			'size' => 100,
			'etag' => 'etag',
			'pages' => null,
			'chars' => null,
			'error' => null,
			'created_at' => 1700000000,
			'claimed_at' => null,
			'finished_at' => null,
			'claim_token' => null,
			'claimed_by_worker_id' => null,
		]);
	}
}
