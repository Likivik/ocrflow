<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Service;

use OCA\OcrFlow\AppInfo\Application;
use OCA\OcrFlow\Db\Job;
use OCP\IConfig;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * The page count a PDF actually has, read before the run is booked.
 *
 * The spend gate needs a number before the engine starts; a file's byte size
 * is not that number. A 92 MB design deck with eight pages was estimated as
 * 1,846 pages and blocked its whole queue. `pdfinfo` reads the page tree, not
 * the page images: fast, low memory, and exact.
 *
 * Every failure returns null. A page count is useful, never required: the
 * caller falls back to the size estimate rather than failing a claim.
 */
class PdfPageCount
{
	/** Give pdfinfo five seconds, then kill it. */
	private const TIMEOUT_SECONDS = 5.0;

	public function __construct(
		private FileExchange $files,
		private ITempManager $temp,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Count the pages of a job's file.
	 *
	 * Returns 1 for a non-PDF (an image is one page), the real count for a
	 * PDF, and null when the file or `pdfinfo` cannot answer.
	 */
	public function forJob(Job $job): ?int
	{
		$split = self::splitPath($job->getPath());
		if ($split === null) {
			return null;
		}

		[$owner, $relative] = $split;

		try {
			$opened = $this->files->open($owner, $relative);
		} catch (\Throwable $e) {
			$this->logger->info('ocrflow: page count: file could not be opened', [
				'job_id' => $job->getId(),
				'reason' => $e->getMessage(),
			]);

			return null;
		}

		$handle = $opened['handle'];
		$isPdf = ($opened['mime'] ?? '') === 'application/pdf'
			|| strtolower(pathinfo((string) ($opened['name'] ?? ''), PATHINFO_EXTENSION)) === 'pdf';
		if (!$isPdf) {
			fclose($handle);

			return 1;
		}

		$path = $this->temp->getTemporaryFile('.pdf');
		if ($path === false) {
			fclose($handle);

			return null;
		}

		try {
			$out = fopen($path, 'wb');
			if ($out === false) {
				return null;
			}
			$copied = stream_copy_to_stream($handle, $out);
			fclose($out);
			if ($copied === false) {
				return null;
			}

			return $this->run($path, (int) $job->getId());
		} finally {
			fclose($handle);
			@unlink($path);
		}
	}

	/**
	 * Parse the one line we trust from pdfinfo. Kept pure for the unit test;
	 * no guessing from `/Count`, which is not present in compressed PDFs.
	 */
	public static function parse(string $output): ?int
	{
		if (preg_match('/^Pages:\s+(\d+)\s*$/m', $output, $match) !== 1) {
			return null;
		}

		$pages = (int) $match[1];

		return $pages > 0 ? $pages : null;
	}

	private function run(string $path, int $jobId): ?int
	{
		$binary = trim((string) $this->config->getAppValue(Application::APP_ID, 'pdfinfo_path', 'pdfinfo'));
		if ($binary === '') {
			$binary = 'pdfinfo';
		}

		$descriptors = [
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];
		$process = @proc_open([$binary, $path], $descriptors, $pipes);
		if (!is_resource($process)) {
			$this->logger->warning('ocrflow: page count: pdfinfo could not start', ['job_id' => $jobId]);

			return null;
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$output = '';
		$errors = '';
		$deadline = microtime(true) + self::TIMEOUT_SECONDS;
		$timedOut = false;

		while (true) {
			$status = proc_get_status($process);
			$output .= (string) stream_get_contents($pipes[1]);
			$errors .= (string) stream_get_contents($pipes[2]);

			if (!$status['running']) {
				break;
			}
			if (microtime(true) >= $deadline) {
				$timedOut = true;
				proc_terminate($process, 9);
				break;
			}
			usleep(50_000);
		}

		$output .= (string) stream_get_contents($pipes[1]);
		$errors .= (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = (int) ($status['exitcode'] ?? -1);
		$closed = proc_close($process);
		if ($exitCode < 0 && $closed >= 0) {
			$exitCode = $closed;
		}

		if ($timedOut || $exitCode !== 0) {
			$this->logger->info('ocrflow: page count: pdfinfo did not answer', [
				'job_id' => $jobId,
				'exit' => $exitCode,
				'timed_out' => $timedOut,
				'error' => trim($errors),
			]);

			return null;
		}

		$pages = self::parse($output);
		if ($pages === null) {
			$this->logger->info('ocrflow: page count: pdfinfo returned no Pages line', ['job_id' => $jobId]);
		}

		return $pages;
	}

	/** @return array{0: string, 1: string}|null */
	private static function splitPath(string $path): ?array
	{
		if (preg_match('#^/([^/]+)/files/(.+)$#', $path, $match) !== 1) {
			return null;
		}

		return [$match[1], $match[2]];
	}
}
