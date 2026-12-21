<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The foreign text layer's producer, as reported by the worker.
 *
 * `skip_ocred_by_suspected_foreign` says the text was written by another
 * tool; `foreign_source` says WHICH tool (Genius Scan, Adobe Scan, ...).
 * It lands on the per-file ledger only: the ledger is the file's durable
 * verdict, while `ocrflow_jobs` is a run log that retention purges. Nullable
 * because every row written before this column has no producer recorded.
 */
class Version001024Date20261221000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('ocrflow_files');
		if (!$table->hasColumn('foreign_source')) {
			$table->addColumn('foreign_source', 'string', [
				'notnull' => false,
				'length' => 512,
			]);
		}
		return $schema;
	}
}
