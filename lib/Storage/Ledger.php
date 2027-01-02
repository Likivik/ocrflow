<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Storage;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\RetryPolicy;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The per-file ledger: one row per file, the file's verdict.
 *
 * `ocrflow_jobs` is a run log — queued, claimed, settled, purged by retention.
 * `ocrflow_files` is the file: it outlives the run that wrote it, and it is
 * what the report reads. The two were one class for as long as the report lived
 * in the queue; they are two subjects and now two classes.
 *
 * Nothing here writes a job row, and nothing here decides whether a job runs —
 * the verdict it returns is an input to that decision, not the decision.
 */
class Ledger
{
	public const STATUS_SKIPPED = 'skipped';
	public const STATUS_ERROR = 'error';

	private const FILES = 'ocrflow_files';

	/**
	 * The audit readers below (`ledgerDrift`, `provenanceCounts`,
	 * `skippedByReason`, `errorReasons`) compare the ledger against the run log,
	 * so they name the other table. They read it; they never write it.
	 */
	private const JOBS = 'ocrflow_jobs';
	public const STATUS_DONE = 'done';

	/** Ids per `IN (`. Nextcloud refuses more than 1 000 on every driver. */
	private const IN_CHUNK = 900;

	public function __construct(
		private IDBConnection $db,
		private RetryPolicy $retryPolicy,
	) {
	}

	/**
	 * The normalized facet key for a foreign producer label: lowercase,
	 * trimmed, whitespace collapsed to `-`. Missing or blank falls under
	 * `unknown`, the same key the panel renders as "Unknown producer".
	 */
	public static function foreignKey(?string $label): string
	{
		if ($label === null) {
			return 'unknown';
		}
		$normalized = preg_replace('/\s+/', '-', trim($label));
		$normalized = strtolower((string) $normalized);
		return $normalized === '' ? 'unknown' : $normalized;
	}

	/**
	 * The raw label a facet shows: the stored producer string, or the
	 * literal `unknown` token the frontend maps to "Unknown producer".
	 */
	public static function foreignLabel(?string $label): string
	{
		if ($label === null || trim($label) === '') {
			return 'unknown';
		}
		return $label;
	}

	/**
	 * The settled facts recorded in the ledger for THIS etag, or null.
	 *
	 * "Settled" is the third verdict class: these bytes were already written
	 * by us (`reason = skip_ocred_by_ocrflow`, spelled either era), so the
	 * question is not "can they ever succeed" (permanent) but "does the
	 * engine that wrote them clear today's bar". The row carries only facts;
	 * {@see EnginePolicy::stampVerdict()} derives the verdict at enqueue.
	 *
	 * @return array{engine: ?string, engine_api: ?string, engine_runtime_name: ?string,
	 *               engine_runtime_version: ?string, engine_model: ?string, engine_version: ?string}|null
	 * @throws Exception
	 */
	public function settledForVersion(int $fileId, ?string $etag): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('engine', 'engine_api', 'engine_runtime_name', 'engine_runtime_version', 'engine_model', 'stamp_input_sha256', 'stamp_produced_at')->from(self::FILES)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('reason', $qb->createNamedParameter(
				array_merge($this->retryPolicy->spellingsOf('skip_ocred_by_ocrflow'), ['skip_produced_by_ocrflow']),
				IQueryBuilder::PARAM_STR_ARRAY,
			)))
			->andWhere($this->etagPredicate($qb, $etag))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			return null;
		}
		$version = isset($row['engine_runtime_version']) && is_string($row['engine_runtime_version']) && $row['engine_runtime_version'] !== ''
			? $row['engine_runtime_version']
			: null;

		return [
			'engine' => isset($row['engine']) && is_string($row['engine']) && $row['engine'] !== '' ? $row['engine'] : null,
			'engine_api' => isset($row['engine_api']) && is_string($row['engine_api']) && $row['engine_api'] !== '' ? $row['engine_api'] : null,
			'engine_runtime_name' => isset($row['engine_runtime_name']) && is_string($row['engine_runtime_name']) && $row['engine_runtime_name'] !== '' ? $row['engine_runtime_name'] : null,
			'engine_runtime_version' => $version,
			'engine_model' => isset($row['engine_model']) && is_string($row['engine_model']) && $row['engine_model'] !== '' ? $row['engine_model'] : null,
			'engine_version' => $version,
		];
	}

	/**
	 * The permanent reason recorded in the ledger for THIS etag, or null.
	 *
	 * This is the half of the dedupe that survives retention: the job row is
	 * history and gets purged, the per-file ledger is the verdict. The row
	 * only blocks when its status is a terminal failure AND its reason is in
	 * the permanent set AND the etag still names the failed bytes — anything
	 * else (a retryable code, an unknown code, a missing row, new bytes)
	 * fails open toward retrying.
	 *
	 * @throws Exception
	 */
	public function permanentFailureForVersion(int $fileId, ?string $etag): ?string
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('reason')->from(self::FILES)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(
				[self::STATUS_ERROR, self::STATUS_SKIPPED],
				IQueryBuilder::PARAM_STR_ARRAY,
			)))
			->andWhere($this->etagPredicate($qb, $etag))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			return null;
		}
		$reason = $row['reason'] ?? null;
		return is_string($reason) && $this->retryPolicy->isPermanent($reason) ? $reason : null;
	}

	/**
	 * The ledger row for a path, or null when this app has never seen it.
	 *
	 * @return array{file_id: int, path: string, status: string, reason: ?string, etag: ?string}|null
	 * @throws Exception
	 */
	public function findFileByPath(string $path): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id', 'path', 'status', 'reason', 'etag')->from(self::FILES)
			->where($qb->expr()->eq('path', $qb->createNamedParameter($path)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			return null;
		}
		return [
			'file_id' => (int) $row['file_id'],
			'path' => (string) $row['path'],
			'status' => (string) $row['status'],
			'reason' => isset($row['reason']) && is_string($row['reason']) ? $row['reason'] : null,
			'etag' => isset($row['etag']) && is_string($row['etag']) ? $row['etag'] : null,
		];
	}

	/**
	 * The operator override (`occ ocrflow:requeue`): forget the permanent
	 * verdict for one file. The ledger keeps its status history; only the
	 * reason is cleared, which is the only column the block reads.
	 *
	 * @throws Exception
	 */
	public function clearPermanentVerdict(int $fileId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::FILES)
			->set('reason', $qb->createNamedParameter(null))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * The ledger rows for these files: one row per file, never purged.
	 *
	 * This is what replaced reading the newest job row. A job row is a run; the
	 * ledger is the file. Reading runs meant a file read once and skipped once
	 * could be described by the wrong one of the two — which is exactly how 405
	 * files came to be labelled "engine not recorded".
	 *
	 * @param list<int> $fileIds
	 * @return array<int, array{status: mixed, reason: mixed, engine: mixed, engine_version: mixed, engine_api: mixed, engine_runtime_name: mixed, engine_runtime_version: mixed, engine_model: mixed}>
	 */
	public function ledgerRowsFor(array $fileIds): array
	{
		$out = [];
		foreach (array_chunk($fileIds, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('file_id', 'status', 'reason', 'engine', 'engine_api', 'engine_runtime_name', 'engine_runtime_version', 'engine_model', 'foreign_source')
				->from(self::FILES)
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$out[(int) $row['file_id']] = [
					'status' => $row['status'],
					'reason' => $row['reason'],
					'engine' => $row['engine'],
					'engine_version' => $row['engine_runtime_version'],
					'engine_api' => $row['engine_api'],
					'engine_runtime_name' => $row['engine_runtime_name'],
					'engine_runtime_version' => $row['engine_runtime_version'],
					'engine_model' => $row['engine_model'],
					'foreign_source' => $row['foreign_source'] ?? null,
				];
			}
		}
		return $out;
	}

	/**
	 * What one ledger/job pair means. Pure, so the audit's two answers can be
	 * tested without a database.
	 *
	 * `produced_relabel` is the one intended difference: a PDF we generated
	 * is `skip_produced_by_ocrflow` in the ledger, while the latest job that
	 * looked at it says `skip_ocred_by_ocrflow` (it was already OCRed).
	 * Everything else — including an error reason on a done row — is drift.
	 *
	 * @param array{status: string, reason: ?string}|null $ledger
	 * @param array{status: string, reason: ?string} $job
	 * @return 'agree'|'produced_relabel'|'drift'
	 */
	public static function classifyDrift(?array $ledger, array $job): string
	{
		if ($ledger === null) {
			return 'drift';
		}
		$ledgerReason = $ledger['reason'] ?? null;
		$jobReason = $job['reason'] ?? null;
		if ($ledger['status'] === self::STATUS_SKIPPED
			&& $ledgerReason === 'skip_produced_by_ocrflow'
			&& $job['status'] === self::STATUS_SKIPPED
			&& $jobReason === 'skip_ocred_by_ocrflow'
		) {
			return 'produced_relabel';
		}
		if ($ledger['status'] === $job['status'] && $ledgerReason === $jobReason) {
			return 'agree';
		}
		return 'drift';
	}

	/**
	 * Ledger errors that a later successful job already disproved.
	 *
	 * The guard is deliberately narrow: the ledger says `done`, its reason is
	 * still an `error_` code, and the latest job is `done` with text and
	 * finished at (or within five seconds of) the ledger's update. That is the
	 * shape of a successful settle whose reason was not cleared — not a newer
	 * unrelated job.
	 *
	 * @return list<array{file_id: int, path: string, ledger_reason: string, job_id: int, chars: int}>
	 */
	public function staleErrorCandidates(?int $fileId = null, int $limit = 500): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id', 'path', 'reason', 'updated_at')
			->from(self::FILES)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_DONE)))
			->andWhere($qb->expr()->like('reason', $qb->createNamedParameter('error_%')))
			->setMaxResults(max(1, $limit));
		if ($fileId !== null) {
			$qb->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		}

		$ledger = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$reason = isset($row['reason']) && is_string($row['reason']) ? $row['reason'] : '';
			if (!str_starts_with($reason, 'error_')) {
				continue;
			}
			$ledger[(int) $row['file_id']] = [
				'file_id' => (int) $row['file_id'],
				'path' => (string) $row['path'],
				'ledger_reason' => $reason,
				'updated_at' => (int) $row['updated_at'],
			];
		}
		if ($ledger === []) {
			return [];
		}

		$mids = [];
		foreach (array_chunk(array_keys($ledger), self::IN_CHUNK) as $chunk) {
			$qbJobs = $this->db->getQueryBuilder();
			$qbJobs->select('file_id')
				->selectAlias($qbJobs->func()->max('id'), 'mid')
				->from(self::JOBS)
				->where($qbJobs->expr()->in('file_id', $qbJobs->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('file_id');
			foreach ($qbJobs->executeQuery()->fetchAll() as $row) {
				$mids[(int) $row['file_id']] = (int) $row['mid'];
			}
		}
		if ($mids === []) {
			return [];
		}

		$jobs = [];
		foreach (array_chunk(array_values($mids), self::IN_CHUNK) as $chunk) {
			$qbJob = $this->db->getQueryBuilder();
			$qbJob->select('id', 'file_id', 'status', 'chars', 'finished_at')
				->from(self::JOBS)
				->where($qbJob->expr()->in('id', $qbJob->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($qbJob->executeQuery()->fetchAll() as $row) {
				$jobs[(int) $row['file_id']] = [
					'id' => (int) $row['id'],
					'status' => (string) $row['status'],
					'chars' => (int) $row['chars'],
					'finished_at' => (int) $row['finished_at'],
				];
			}
		}

		$out = [];
		foreach ($ledger as $id => $row) {
			$job = $jobs[$id] ?? null;
			if ($job === null || $job['status'] !== self::STATUS_DONE || $job['chars'] <= 0) {
				continue;
			}
			if ($row['updated_at'] <= 0 || $job['finished_at'] < $row['updated_at'] - 5) {
				continue;
			}
			$out[] = [
				'file_id' => $row['file_id'],
				'path' => $row['path'],
				'ledger_reason' => $row['ledger_reason'],
				'job_id' => $job['id'],
				'chars' => $job['chars'],
			];
		}
		return $out;
	}

	/**
	 * Clear one stale error, only if the row still says exactly what the
	 * operator inspected. A changed row is not repaired by a stale command.
	 */
	public function clearStaleError(int $fileId, string $expectedReason): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::FILES)
			->set('reason', $qb->createNamedParameter(null))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_DONE)))
			->andWhere($qb->expr()->eq('reason', $qb->createNamedParameter($expectedReason)));
		return $qb->executeStatement();
	}

	/**
	 * Ledger rows that disagree with the file's last settled job row.
	 *
	 * The report reads the ledger, so the ledger must be right. Every settle
	 * path is supposed to write it; this finds the ones that did not. Read-only
	 * by construction — it is an audit, not a repair.
	 *
	 * @return array{total: int, produced_relabel: int, rows: list<array{file_id: int, ledger_status: string, ledger_reason: ?string, job_status: string, job_reason: ?string}>}
	 */
	public function ledgerDrift(int $limit = 500): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id')
			->selectAlias($qb->func()->max('id'), 'mid')
			->from(self::JOBS)
			->where($qb->expr()->in('status', $qb->createNamedParameter(
				[self::STATUS_DONE, self::STATUS_SKIPPED, self::STATUS_ERROR],
				IQueryBuilder::PARAM_STR_ARRAY,
			)))
			->groupBy('file_id');
		$mids = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$mids[(int) $row['mid']] = (int) $row['file_id'];
		}
		if ($mids === []) {
			return ['total' => 0, 'rows' => []];
		}

		$jobs = [];
		$qbJobs = $this->db->getQueryBuilder();
		$qbJobs->select('id', 'status', 'reason_code')
			->from(self::JOBS)
			->where($qbJobs->expr()->in('id', $qbJobs->createNamedParameter(array_keys($mids), IQueryBuilder::PARAM_INT_ARRAY)));
		foreach ($qbJobs->executeQuery()->fetchAll() as $row) {
			$jobs[$mids[(int) $row['id']]] = [
				'status' => (string) $row['status'],
				'reason' => $row['reason_code'] === null ? null : (string) $row['reason_code'],
			];
		}

		$ledger = [];
		$qbLedger = $this->db->getQueryBuilder();
		$qbLedger->select('file_id', 'status', 'reason')
			->from(self::FILES)
			->where($qbLedger->expr()->in('file_id', $qbLedger->createNamedParameter(array_keys($jobs), IQueryBuilder::PARAM_INT_ARRAY)));
		foreach ($qbLedger->executeQuery()->fetchAll() as $row) {
			$ledger[(int) $row['file_id']] = [
				'status' => (string) $row['status'],
				'reason' => $row['reason'] === null ? null : (string) $row['reason'],
			];
		}

		// `limit` caps what is printed, never what is examined — a truncated
		// audit that reports "no drift" because it looked at 500 files is worse
		// than no audit at all.
		$total = 0;
		$producedRelabel = 0;
		$out = [];
		foreach ($jobs as $fileId => $job) {
			$kind = self::classifyDrift($ledger[$fileId] ?? null, $job);
			if ($kind === 'agree') {
				continue;
			}
			if ($kind === 'produced_relabel') {
				$producedRelabel++;
				continue;
			}
			$row = $ledger[$fileId] ?? null;
			$total++;
			if (count($out) >= $limit) {
				continue;
			}
			$out[] = [
				'file_id' => $fileId,
				'ledger_status' => $row === null ? '(no ledger row)' : $row['status'],
				'ledger_reason' => $row === null ? null : $row['reason'],
				'job_status' => $job['status'],
				'job_reason' => $job['reason'],
			];
		}
		return ['total' => $total, 'produced_relabel' => $producedRelabel, 'rows' => $out];
	}

	/**
	 * What read these files, and with which engine version.
	 *
	 * The per-file ledger keeps provenance (`engine`, `engine_version`) and is
	 * never purged, so this is the durable answer to "is my archive read, and
	 * by whom" — the question a person actually has. Job rows are runs; the
	 * ledger is the state of the file.
	 *
	 * @return list<array{engine: ?string, version: ?string, model: ?string, count: int}>
	 */
	public function provenanceCounts(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('engine', 'engine_runtime_version', 'engine_model')
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::FILES)
			->groupBy('engine')
			->groupBy('engine_runtime_version')
			->groupBy('engine_model')
			->orderBy('n', 'DESC');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[] = [
				'engine' => isset($row['engine']) && $row['engine'] !== '' ? (string) $row['engine'] : null,
				'version' => isset($row['engine_runtime_version']) && $row['engine_runtime_version'] !== '' ? (string) $row['engine_runtime_version'] : null,
				'model' => isset($row['engine_model']) && $row['engine_model'] !== '' ? (string) $row['engine_model'] : null,
				'count' => (int) $row['n'],
			];
		}
		return $out;
	}

	/**
	 * Skipped rows by reason code, biggest first.
	 *
	 * One "Skipped" number hides six different decisions: a photo, a born-digital
	 * PDF, our own stamp, a foreign tesseract layer, an unsupported type. They
	 * mean opposite things to the person reading the panel, so the count is split
	 * where the decision was made — on `reason_code`, which the worker already
	 * records.
	 *
	 * @return array<string, int> code => count, biggest first
	 */
	public function skippedByReason(): array
	{
		return $this->reasonsForStatus(self::STATUS_SKIPPED);
	}

	/**
	 * Error rows by reason code, biggest first — the mirror of the skip split,
	 * so the three blocks the panel shows (read / not read / needs you) each
	 * answer with the sentence the app already writes for the code.
	 *
	 * @return array<string, int>
	 */
	public function errorReasons(): array
	{
		return $this->reasonsForStatus(self::STATUS_ERROR);
	}

	/**
	 * @return array<string, int>
	 */
	private function reasonsForStatus(string $status): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('reason_code')
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::JOBS)
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->groupBy('reason_code');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			// An empty code is a real bucket, not noise: the pre-worker rows
			// were skipped before reason codes existed, and dropping them here
			// would make the parts stop adding up to the total.
			$out[(string) ($row['reason_code'] ?? '')] = (int) $row['n'];
		}
		arsort($out);
		return $out;
	}

	/**
	 * Distinct error reason codes the ledger holds as settled file state, with counts.
	 *
	 * The attention header and the error card must be one number. They are only
	 * one number when every error code the ledger holds is worklist-visible
	 * (`needs_fix` or `wait`, plus `redo`); a code with any other verdict is
	 * counted inside the error block but absent from the worklist, and the
	 * panel would silently show two different attention numbers. This is the
	 * query that lets `ledger:check` catch exactly that.
	 *
	 * @return array<string, int> code => count, biggest first
	 */
	public function errorCodesInLedger(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('reason')
			->selectAlias($qb->func()->count('*'), 'n')
			->from(self::FILES)
			->where($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_DONE)))
			->andWhere($qb->expr()->like('reason', $qb->createNamedParameter('error_%')))
			->groupBy('reason');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[(string) ($row['reason'] ?? '')] = (int) $row['n'];
		}
		arsort($out);
		return $out;
	}

	/**
	 * `etag = ?` or `etag IS NULL`. An unknown version never matches a known one,
	 * in either direction: "we do not know which version this is" is not "this
	 * version is already done".
	 */
	private function etagPredicate(IQueryBuilder $qb, ?string $etag): string
	{
		return $etag === null
			? $qb->expr()->isNull('etag')
			: $qb->expr()->eq('etag', $qb->createNamedParameter($etag));
	}

	public function recordFile(Job $job, string $status, array $result): void
	{
		if ($job->getFileId() === null) {
			return;
		}

		// The ledger `reason` carries the vocabulary CODE, not the worker's
		// free text: the code is the machine verdict enqueue matches against
		// after the job row is purged, and free text cannot be matched. The
		// free text stays on the job row, where the status endpoint reads it.
		// Codes are written in the NEW vocabulary: an old-spelling code from
		// a pre-0.1.5 worker is canonicalised on the way in, so the ledger
		// never grows another old name.
		$reason = $result['reason_code'] ?? null;
		if (is_string($reason)) {
			$reason = $this->retryPolicy->canonical($reason);
		} elseif ($reason === null && isset($result['reason']) && is_string($result['reason'])) {
			$reason = $result['reason'];
		}
		// A done job has no failure reason. The result payload can still carry
		// the previous attempt's code (file 19312 did), and the panel reads
		// this column: keeping it put a live error on a file that was read.
		if ($status === self::STATUS_DONE) {
			$reason = null;
		}
		$engine = $result['engine'] ?? null;
		$model = $result['engine_model'] ?? null;
		$runtimeVersion = $result['engine_runtime_version'] ?? null;
		$foreignSource = isset($result['foreign_source']) && is_string($result['foreign_source']) && trim($result['foreign_source']) !== ''
			? trim($result['foreign_source'])
			: null;

		$settledSha256Explicit = isset($result['settled_sha256']) && is_string($result['settled_sha256']);
		$settledUnderLockExplicit = isset($result['settled_under_lock']);

		$this->writeLedger(
			$job->getFileId(),
			$job->getPath(),
			$job->getSize(),
			$job->getEtag(),
			$status,
			$reason,
			$engine,
			$result['engine_api'] ?? null,
			$result['engine_runtime_name'] ?? null,
			$runtimeVersion,
			$model,
			$result['stamp_version'] ?? null,
			// What the file looks like after the run, so "already processed?"
			// can be answered without trusting an etag a lock moves on purpose.
			// The hash of the file as the run leaves it. A write path passes the
			// hash of the bytes it wrote; every other terminal leaves the source
			// untouched, so the source hash IS the aftermath.
			$settledSha256Explicit
				? $result['settled_sha256']
				: $job->getSourceSha256(),
			$settledUnderLockExplicit
				? (bool) $result['settled_under_lock']
				: ($job->getRunEtag() !== null),
			isset($result['settled_mtime']) ? (int) $result['settled_mtime'] : null,
			foreignSource: $foreignSource,
			settledSha256Explicit: $settledSha256Explicit,
			settledUnderLockExplicit: $settledUnderLockExplicit,
		);
	}

	/**
	 * The ledger's latest row for a file, whatever etag it carries.
	 *
	 * The enqueue check needs a version's *aftermath* — hash, size, mtime and
	 * whether the run held a lock — not just "the row for this etag". A lock
	 * bump leaves the file on an etag no row mentions, and this is where that
	 * gap is closed.
	 *
	 * @return array{etag: ?string, status: string, reason: ?string, size: ?int,
	 *               mtime: ?int, settled_sha256: ?string, settled_under_lock: ?bool}|null
	 */
	public function identityFor(int $fileId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('etag', 'status', 'reason', 'size', 'mtime', 'settled_sha256', 'settled_under_lock')
			->from(self::FILES)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->orderBy('updated_at', 'DESC')
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			return null;
		}

		return [
			'etag' => isset($row['etag']) && is_string($row['etag']) ? $row['etag'] : null,
			'status' => (string) $row['status'],
			'reason' => isset($row['reason']) && is_string($row['reason']) ? $row['reason'] : null,
			'size' => isset($row['size']) ? (int) $row['size'] : null,
			'mtime' => isset($row['mtime']) ? (int) $row['mtime'] : null,
			'settled_sha256' => isset($row['settled_sha256']) && is_string($row['settled_sha256']) ? $row['settled_sha256'] : null,
			'settled_under_lock' => isset($row['settled_under_lock']) ? (bool) $row['settled_under_lock'] : null,
		];
	}

	/**
	 * The five engine facts a finished source recorded, if any.
	 *
	 * A result file is written by us, not read by an engine, but it inherits
	 * the provenance of the source it was made from. Only recorded values
	 * come back; empty and missing are both null.
	 *
	 * @return array{engine: ?string, engine_api: ?string, engine_runtime_name: ?string, engine_runtime_version: ?string, engine_model: ?string}
	 */
	public function provenanceFor(int $fileId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('engine', 'engine_api', 'engine_runtime_name', 'engine_runtime_version', 'engine_model', 'stamp_input_sha256', 'stamp_produced_at')
			->from(self::FILES)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();

		$fact = static fn (string $key): ?string => (
			is_array($row) && isset($row[$key]) && is_string($row[$key]) && $row[$key] !== ''
				? $row[$key]
				: null
		);

		return [
			'engine' => $fact('engine'),
			'engine_api' => $fact('engine_api'),
			'engine_runtime_name' => $fact('engine_runtime_name'),
			'engine_runtime_version' => $fact('engine_runtime_version'),
			'engine_model' => $fact('engine_model'),
			'stamp_input_sha256' => $fact('stamp_input_sha256'),
			'stamp_produced_at' => $fact('stamp_produced_at'),
		];
	}

	public function writeLedger(
		int $fileId,
		string $path,
		?int $size,
		?string $etag,
		string $status,
		?string $reason,
		?string $engine,
		?string $engineApi,
		?string $engineRuntimeName,
		?string $engineRuntimeVersion,
		?string $engineModel,
		?string $stampVersion,
		?string $settledSha256 = null,
		?bool $settledUnderLock = null,
		?int $mtime = null,
		bool $settle = false,
		?string $stampInputSha256 = null,
		?string $stampProducedAt = null,
		?string $foreignSource = null,
		bool $settledSha256Explicit = true,
		bool $settledUnderLockExplicit = true,
	): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select(
			'id',
			'etag',
			'reason',
			'engine',
			'engine_api',
			'engine_runtime_name',
			'engine_runtime_version',
			'engine_model',
			'stamp_version',
			'settled_sha256',
			'settled_under_lock',
			'mtime',
			'stamp_input_sha256',
			'stamp_produced_at',
		)->from(self::FILES)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$existing = $qb->executeQuery()->fetch();
		$exists = $existing !== false;

		// A finish for the SOURCE version must not drag the ledger back to
		// the source etag when our own write-back settle has already
		// recorded the PRODUCED one: the OCR-in-place path settles the new
		// etag (putFile), then the worker's `result` closes the job for the
		// old etag. The settle's facts are the newer truth about the bytes
		// on disk, so they survive; only the status follows the job.
		if ($exists && !$settle
			&& is_string($existing['reason'] ?? null)
			&& in_array($existing['reason'], $this->retryPolicy->spellingsOf('skip_ocred_by_ocrflow'), true)
			&& is_string($existing['etag'] ?? null)
			&& $existing['etag'] !== $etag
		) {
			$etag = $existing['etag'];
			$engine = is_string($existing['engine'] ?? null) ? $existing['engine'] : $engine;
			$engineApi = is_string($existing['engine_api'] ?? null) && $existing['engine_api'] !== '' ? $existing['engine_api'] : $engineApi;
			$engineRuntimeName = is_string($existing['engine_runtime_name'] ?? null) && $existing['engine_runtime_name'] !== '' ? $existing['engine_runtime_name'] : $engineRuntimeName;
			$engineRuntimeVersion = is_string($existing['engine_runtime_version'] ?? null) && $existing['engine_runtime_version'] !== '' ? $existing['engine_runtime_version'] : $engineRuntimeVersion;
			$engineModel = is_string($existing['engine_model'] ?? null) && $existing['engine_model'] !== '' ? $existing['engine_model'] : $engineModel;
			if ((!is_string($stampVersion) || $stampVersion === '')
				&& is_string($existing['stamp_version'] ?? null) && $existing['stamp_version'] !== ''
			) {
				$stampVersion = $existing['stamp_version'];
			}
			// The settle's aftermath and stamp facts describe the produced
			// bytes. A source-finalization finish carries fallback identity
			// (the source hash / lock presence), not a newer written version,
			// so keep the produced facts unless the caller supplied one.
			if (is_string($existing['settled_sha256'] ?? null) && $existing['settled_sha256'] !== ''
				&& (!$settledSha256Explicit || $settledSha256 === null || $settledSha256 === '')
			) {
				$settledSha256 = $existing['settled_sha256'];
			}
			if (isset($existing['settled_under_lock'])
				&& (!$settledUnderLockExplicit || $settledUnderLock === null)
			) {
				$settledUnderLock = (bool) $existing['settled_under_lock'];
			}
			if (isset($existing['mtime']) && $mtime === null) {
				$mtime = (int) $existing['mtime'];
			}
			if ((!is_string($stampInputSha256) || $stampInputSha256 === '')
				&& is_string($existing['stamp_input_sha256'] ?? null) && $existing['stamp_input_sha256'] !== ''
			) {
				$stampInputSha256 = $existing['stamp_input_sha256'];
			}
			if ((!is_string($stampProducedAt) || $stampProducedAt === '')
				&& is_string($existing['stamp_produced_at'] ?? null) && $existing['stamp_produced_at'] !== ''
			) {
				$stampProducedAt = $existing['stamp_produced_at'];
			}
		}

		// A finish that carries no reason code must not erase the verdict the
		// write already recorded — except on a success. A file that now reads
		// is done; keeping `error_app_answered_5xx` from an earlier attempt
		// leaves a live error on a file the app just read.
		if ($exists && !$settle && $reason === null && $status !== 'done'
			&& is_string($existing['reason'] ?? null)
			&& $existing['reason'] !== ''
		) {
			$reason = $existing['reason'];
		}

		// Parameters belong to the builder that created them. Binding them on the
		// SELECT builder and executing the INSERT/UPDATE on another raises
		// "Named parameter dcValue2 does not have a bound value" at run time —
		// which made every finished job answer 500, on the success path as well
		// as the failure path. Caught by the integration smoke; no unit test can
		// see it, because it is a property of the query builder, not of our data.
		$w = $this->db->getQueryBuilder();
		$values = [
			'status' => $w->createNamedParameter($status),
			'reason' => $w->createNamedParameter($reason),
			'engine' => $w->createNamedParameter($engine),
			'engine_api' => $w->createNamedParameter($engineApi),
			'engine_runtime_name' => $w->createNamedParameter($engineRuntimeName),
			// What the engine bar is compared against: a file OCR'd below
			// the bar is a redo candidate, not a frozen verdict.
			'engine_runtime_version' => $w->createNamedParameter($engineRuntimeVersion),
			'engine_model' => $w->createNamedParameter($engineModel),
			'stamp_version' => $w->createNamedParameter($stampVersion),
			'path' => $w->createNamedParameter($path),
			'size' => $w->createNamedParameter($size, IQueryBuilder::PARAM_INT),
			'etag' => $w->createNamedParameter($etag),
			'stamp_input_sha256' => $w->createNamedParameter($stampInputSha256),
			'stamp_produced_at' => $w->createNamedParameter($stampProducedAt),
			'foreign_source' => $w->createNamedParameter($foreignSource),
			'settled_sha256' => $w->createNamedParameter($settledSha256),
			'settled_under_lock' => $settledUnderLock === null
				? $w->createNamedParameter(null)
				: $w->createNamedParameter($settledUnderLock, IQueryBuilder::PARAM_BOOL),
			'mtime' => $w->createNamedParameter($mtime, IQueryBuilder::PARAM_INT),
			'updated_at' => $w->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		];
		if ($exists) {
			$w->update(self::FILES);
			foreach ($values as $column => $param) {
				$w->set($column, $param);
			}
			$w->where($w->expr()->eq('file_id', $w->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		} else {
			$w->insert(self::FILES)
				->values($values + [
					'file_id' => $w->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				]);
		}
		$w->executeStatement();
	}
}
