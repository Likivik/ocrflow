<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use RuntimeException;

/**
 * Engine provenance as separate facts.
 *
 * `engine_version` held three different things: a Python SDK version for
 * Google, a CLI binary version for Tesseract, and a model name for MiniMax.
 * Add `engine_runtime_version`, `engine_api`, `engine_runtime_name` and
 * `engine_model`, copy the old value, and label the historical Google rows.
 * `001020` drops the old column after this step has committed.
 *
 * Only Google can be labelled without guessing: every row written by this
 * app with `engine = google` called `google.cloud.vision_v1`.
 */
class Version001019Date20261203060000 extends SimpleMigrationStep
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
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('ocrflow_files')) {
			$table = $schema->getTable('ocrflow_files');
			if (!$table->hasColumn('engine_runtime_version')) {
				$table->addColumn('engine_runtime_version', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_api')) {
				$table->addColumn('engine_api', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_runtime_name')) {
				$table->addColumn('engine_runtime_name', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_model')) {
				$table->addColumn('engine_model', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
		}

		if ($schema->hasTable('ocrflow_pending_results')) {
			$table = $schema->getTable('ocrflow_pending_results');
			if (!$table->hasColumn('engine_runtime_version')) {
				$table->addColumn('engine_runtime_version', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_api')) {
				$table->addColumn('engine_api', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_runtime_name')) {
				$table->addColumn('engine_runtime_name', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
			if (!$table->hasColumn('engine_model')) {
				$table->addColumn('engine_model', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		$schema = $schemaClosure();

		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			if (!$schema->hasTable($name)) {
				continue;
			}

			$copied = $this->connection->executeStatement(
				'UPDATE `*PREFIX*' . $name . '`'
				. ' SET `engine_runtime_version` = `engine_version`'
				. ' WHERE `engine_version` IS NOT NULL AND `engine_runtime_version` IS NULL'
			);
			$output->info('ocrflow: ' . $copied . ' ' . $name . ' row(s) copied from engine_version');

			$uncopied = (int) $this->connection->executeQuery(
				'SELECT COUNT(*) FROM `*PREFIX*' . $name . '`'
				. ' WHERE `engine_version` IS NOT NULL AND `engine_runtime_version` IS NULL'
			)->fetchOne();
			if ($uncopied > 0) {
				throw new RuntimeException(
					$name . ' still has ' . $uncopied . ' uncopied engine_version row(s)'
				);
			}

			$changed = $this->connection->executeStatement(
				'UPDATE `*PREFIX*' . $name . '`'
				. ' SET `engine_api` = :api, `engine_runtime_name` = :runtimeName'
				. ' WHERE `engine` = :engine'
				. ' AND (`engine_api` IS NULL OR `engine_runtime_name` IS NULL)',
				[
					'api' => 'google.cloud.vision_v1',
					'runtimeName' => 'google-cloud-vision',
					'engine' => 'google',
				],
			);
			$output->info('ocrflow: ' . $changed . ' ' . $name . ' Google row(s) labelled');
		}
	}
}
