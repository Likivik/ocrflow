<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Repair the paths that `Batch` wrote in filecache's relative shape.
 *
 * A filecache path is `files/Notes/scan.pdf`; every reader expects the full
 * Nextcloud path `/alice/files/Notes/scan.pdf`. The disk scan now normalises
 * at the write boundary, and this one-way migration repairs the rows already
 * stored. Only `home::` storages are touched: an external storage has no uid
 * to prefix with, and its rows are not this app's personal scope.
 */
class Version001021Date20261207180000 extends SimpleMigrationStep
{
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		return null;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		// This app is PostgreSQL-only. The double quotes are standard SQL and
		// let the exact statements be pasted into psql for the preflight check;
		// the Nextcloud adapter rewrites *PREFIX* but does not need to rewrite
		// these quotes. app-smoke.sh runs the migration on a fresh database, so
		// a dialect error fails the gate rather than only the mock test.
		$jobs = $this->connection->executeStatement(<<<'SQL'
			UPDATE "*PREFIX*ocrflow_jobs" AS j
			SET "path" = '/' || substr(s.id, 7) || '/' || j."path"
			FROM "*PREFIX*filecache" AS f
			INNER JOIN "*PREFIX*storages" AS s ON s.numeric_id = f.storage
			WHERE f.fileid = j."file_id"
			  AND s.id LIKE 'home::%'
			  AND j."path" LIKE 'files/%'
			SQL);
		$files = $this->connection->executeStatement(<<<'SQL'
			UPDATE "*PREFIX*ocrflow_files" AS l
			SET "path" = '/' || substr(s.id, 7) || '/' || l."path"
			FROM "*PREFIX*filecache" AS f
			INNER JOIN "*PREFIX*storages" AS s ON s.numeric_id = f.storage
			WHERE f.fileid = l."file_id"
			  AND s.id LIKE 'home::%'
			  AND l."path" LIKE 'files/%'
			SQL);

		$output->info('ocrflow: ' . ($jobs + $files) . ' malformed path row(s) rewritten to the full Nextcloud path');
	}
}
