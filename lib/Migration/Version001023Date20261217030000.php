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
 * The ledger mirrors the stamp's identity facts (001019 taught that when
 * the ledger and the stamp split, the stamp silently lagged). Stamp 0.5
 * carries two facts the ledger had no home for: which bytes went IN
 * (`stamp_input_sha256` — the settled hash describes the bytes OUT) and
 * when the OCR itself ran (`stamp_produced_at` — `finished_at` is the app's
 * settlement time, not the worker's moment). Both nullable: rows settled
 * before stamp 0.5 simply have no stamp facts.
 */
class Version001023Date20261217030000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('ocrflow_files');
		if (!$table->hasColumn('stamp_input_sha256')) {
			$table->addColumn('stamp_input_sha256', 'string', [
				'notnull' => false,
				'length' => 128,
			]);
		}
		if (!$table->hasColumn('stamp_produced_at')) {
			$table->addColumn('stamp_produced_at', 'string', [
				'notnull' => false,
				'length' => 64,
			]);
		}
		return $schema;
	}
}
