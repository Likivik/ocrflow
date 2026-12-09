<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Service;

use OCP\IDBConnection;

/**
 * Relabel the historical image-to-PDF outputs that still exist.
 *
 * The panel used to call every PDF that OcrFlow had touched "read". That was
 * true of the source image, not of the row that holds the produced PDF. The
 * fix is a data repair, not a migration: it must be dry-runnable, and it must
 * refuse to write unless the historical set is exactly the set we measured.
 *
 * The predicate is deliberately narrow. A row is a candidate only when:
 *  - its ledger reason is the old "we OCRed it" one,
 *  - its path is a PDF inside a user's files,
 *  - a completed job exists for an image with the same stem,
 *  - that image is no longer in filecache.
 *
 * A candidate is live only when its own produced PDF is still in filecache.
 * Dead candidates are reported and left alone: rewriting a row whose file is
 * gone would make the panel count a file nobody can open.
 */
class ProducedBackfill
{
	public const MATCHED = 595;
	public const LIVE = 592;

	/** The exact historical set. */
	private const CANDIDATES = <<<'SQL'
WITH candidates AS (
	SELECT f.file_id
	FROM *PREFIX*ocrflow_files AS f
	WHERE f.reason = 'skip_ocred_by_ocrflow'
	  AND f.path LIKE '/%/files/%.pdf'
	  AND EXISTS (
		  SELECT 1
		  FROM *PREFIX*ocrflow_jobs AS j
		  WHERE j.status = 'done'
			AND j.path ~* '\.(jpe?g|png|tiff?|webp|heic)$'
			AND regexp_replace(j.path, '\.[^.]+$', '') || '.pdf' = f.path
			AND NOT EXISTS (
				SELECT 1
				FROM *PREFIX*filecache AS c
				WHERE c.path = regexp_replace(j.path, '^/[^/]+/', '')
			)
	  )
)
SQL;

	public function __construct(private IDBConnection $db)
	{
	}

	/** The write statement, exposed so a test can pin its shape. */
	public static function sql(): string
	{
		return self::CANDIDATES . <<<'SQL'
,
live AS (
	SELECT candidates.file_id
	FROM candidates
	INNER JOIN *PREFIX*filecache AS p ON p.fileid = candidates.file_id
)
UPDATE *PREFIX*ocrflow_files AS f
SET reason = 'skip_produced_by_ocrflow'
FROM live
WHERE f.file_id = live.file_id
SQL;
	}

	/**
	 * @return array{matched: int, live: int, dead: int}
	 */
	public function count(): array
	{
		$row = $this->db->executeQuery(self::CANDIDATES . <<<'SQL'
,
live AS (
	SELECT candidates.file_id
	FROM candidates
	INNER JOIN *PREFIX*filecache AS p ON p.fileid = candidates.file_id
)
SELECT COUNT(*) AS matched, COUNT(live.file_id) AS live
FROM candidates
LEFT JOIN live ON live.file_id = candidates.file_id
SQL)->fetch();

		$matched = (int) ($row['matched'] ?? 0);
		$live = (int) ($row['live'] ?? 0);

		return [
			'matched' => $matched,
			'live' => $live,
			'dead' => max(0, $matched - $live),
		];
	}

	/** @return int rows relabelled */
	public function execute(): int
	{
		return $this->db->executeStatement(self::sql());
	}
}
