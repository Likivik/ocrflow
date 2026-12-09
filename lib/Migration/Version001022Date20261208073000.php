<?php

declare(strict_types=1);

namespace OCA\OcrFlow\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Give the one PDF OcrFlow wrote its own verdict.
 *
 * Before this, a produced PDF settled as "OCRed by OcrFlow" with no runtime
 * facts, so the panel showed it as a second Google row. Only a row that is
 * still in the live tree and has a sibling source with the full facts is
 * touched; trashed legacy rows keep their history.
 */
class Version001022Date20261208073000 extends SimpleMigrationStep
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
		// The produced row keeps its own stamp_version: that is the worker
		// version that wrote the PDF, not the source's reader version.
		$this->connection->executeStatement(<<<'SQL'
UPDATE *PREFIX*ocrflow_files AS produced
SET "reason" = 'skip_produced_by_ocrflow',
	"engine" = source."engine",
	"engine_api" = source."engine_api",
	"engine_runtime_name" = source."engine_runtime_name",
	"engine_runtime_version" = source."engine_runtime_version",
	"engine_model" = source."engine_model"
FROM *PREFIX*ocrflow_files AS source
WHERE produced."reason" = 'skip_ocred_by_ocrflow'
	AND produced."engine" = 'google'
	AND produced."engine_runtime_version" IS NULL
	AND produced."path" LIKE '/%/files/%.pdf'
	AND source."path" = regexp_replace(produced."path", '\.pdf$', '.jpg')
	AND source."engine" IS NOT NULL
	AND source."engine_runtime_name" IS NOT NULL
	AND source."engine_runtime_version" IS NOT NULL
	AND EXISTS (
		SELECT 1
		FROM *PREFIX*filecache AS live
		WHERE live."path" = regexp_replace(produced."path", '^/[^/]+/', '')
	)
SQL);
	}
}
