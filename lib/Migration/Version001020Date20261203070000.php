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
 * Drop the overloaded `engine_version` column.
 *
 * 001019 adds `engine_runtime_version`, copies every value into it, and refuses
 * to finish while a value is uncopied. This step only removes the old column,
 * after that copy has committed — the two steps exist because Doctrine's Table
 * has no renameColumn() in DBAL 4.
 */
class Version001020Date20261203070000 extends SimpleMigrationStep
{
	/**
	 * @param array<string, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		$schema = $schemaClosure();
		$changed = false;

		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			if (!$schema->hasTable($name)) {
				continue;
			}
			$table = $schema->getTable($name);
			if ($table->hasColumn('engine_version')) {
				$table->dropColumn('engine_version');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
