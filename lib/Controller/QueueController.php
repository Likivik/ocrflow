<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Controller;

use OCA\OcrFlow\AppInfo\Application;
use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\SettlementService;
use OCA\OcrFlow\Service\UserScope;
use OCA\OcrFlow\Service\SpendPolicy;
use OCA\OcrFlow\Storage\SpendJournal;
use OCA\OcrFlow\Db\WorkerRegistry;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\OCSController;
use OCA\OcrFlow\Service\FileExchange;
use OCA\OcrFlow\Service\PendingResults;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The worker plane. Nothing here is reachable without the shared secret that
 * `occ ocrflow:worker:secret` prints for the operator to put in the container.
 *
 * Not `@NoAdminRequired`-style user auth: the worker is not a user, and giving
 * it a user's credentials would let a compromised container read every file that
 * user can read, which is more than it needs.
 */
use OCA\OcrFlow\Service\Locks;
use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Service\SlotsPolicy;

class QueueController extends OCSController
{
	/** How many candidates one claim request may consider. */
	private const CLAIM_CANDIDATES = 50;

	public function __construct(
		string $appName,
		IRequest $request,
		private JobStore $jobStore,
		private SettlementService $settlement,
		private IConfig $config,
		private LoggerInterface $logger,
		private FileExchange $files,
		private RetryPolicy $retryPolicy,
		private WorkerRegistry $workers,
		private ?PendingResults $pendingResults = null,
		// Optional so every existing caller (and every existing test) keeps
		// working: the policy is derivable from the config we already hold.
		private ?SlotsPolicy $slots = null,
		// The spend journal is the only writer of spend state: the claim
		// books the run before the worker may spend, and every give-back
		// path releases it.
		private ?SpendJournal $spend = null,
		private ?SpendPolicy $spendPolicy = null,
		// The files_lock door: optional so every existing test keeps working,
		// null-safe at each call site.
		private ?Locks $locks = null,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Hand a job's file to the worker, read as the user who owns it.
	 *
	 * This is the whole point of the endpoint: the worker never holds a
	 * Nextcloud identity. It presents the shared secret, the app opens the file
	 * in the owner's tree and streams the bytes back. A container therefore
	 * cannot read anything the queue did not hand it, and no account password
	 * exists to leak, rotate, or scope.
	 */
	#[PublicPage]
	public function file(int $id): Http\Response|DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		$job = $this->jobStore->getById($id);
		if (($refused = $this->claimGuard($id, $job, false)) !== null) {
			return $refused;
		}

		$split = self::splitPath((string) $job->getPath());
		if ($split === null) {
			return new DataResponse(['message' => 'job path is not <user>/files/<relative>'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		[$owner, $relative] = $split;

		try {
			$opened = $this->files->open($owner, $relative);
		} catch (NotFoundException) {
			// The file was moved or deleted after the job was queued. Report it
			// as gone so the worker stops retrying and the row can be closed.
			return new DataResponse(['message' => 'file no longer exists'], Http::STATUS_NOT_FOUND);
		}

		$stat = fstat($opened['handle']);
		if (is_array($stat) && (int) ($stat['size'] ?? 0) === 0) {
			// The source is empty on disk. The worker refuses an empty stream by
			// design; naming the cause here turns a retryable-looking transport
			// fault into a terminal data problem the worker can classify as
			// empty_source.
			if (is_resource($opened['handle'])) {
				fclose($opened['handle']);
			}
			return new DataResponse(
				['message' => 'file is empty', 'reason_code' => 'error_source_file_zero_bytes'],
				Http::STATUS_UNPROCESSABLE_ENTITY,
			);
		}

		// The ladder's second rung needs the hash of the exact bytes the
		// worker received — not a re-read of the file, which may already be
		// the newer version. So the download is buffered through a
		// php://temp stream (spills to disk past 2 MiB) while it is hashed,
		// and the served bytes and the recorded hash are the same bytes by
		// construction.
		$hash = hash_init('sha256');
		$served = fopen('php://temp', 'rb+');
		if ($served === false) {
			if (is_resource($opened['handle'])) {
				fclose($opened['handle']);
			}
			return new DataResponse(['message' => 'cannot buffer the download'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		while (($chunk = fread($opened['handle'], 1 << 20)) !== false && $chunk !== '') {
			hash_update($hash, $chunk);
			fwrite($served, $chunk);
		}
		fclose($opened['handle']);
		rewind($served);

		try {
			$this->jobStore->recordSourceHash($id, hash_final($hash));
		} catch (\Throwable $hashWriteFailed) {
			// Not fatal for the download: without the hash the ladder
			// simply cannot prove the bytes match, and fails safe toward
			// the stash on a conflict.
			$this->logger->warning('ocrflow: job ' . $id . ' downloaded without its source hash: ' . $hashWriteFailed->getMessage());
		}

		// StreamResponse takes (pathOrHandle, int $status, array $headers). Passing
		// the handle second put a resource where an int belongs and every fetch
		// answered 500 "Argument #2 ($status) must be of type int, resource given".
		$response = new StreamResponse($served, Http::STATUS_OK, ['Content-Type' => $opened['mime']]);
		$response->addHeader(
			'Content-Disposition',
			'attachment; filename="' . rawurlencode($opened['name']) . '"',
		);
		$response->cacheFor(0);
		return $response;
	}

	/**
	 * Take the processed file back from the worker and store it as the owner.
	 *
	 * The write side of `file()`. Same rule: the worker proves it is the worker,
	 * the app does the filesystem work in the owner's tree, so a container holds
	 * no credentials and can only write paths the queue handed it.
	 */
	#[PublicPage]
	public function putFile(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		$job = $this->jobStore->getById($id);
		if (($refused = $this->claimGuard($id, $job)) !== null) {
			return $refused;
		}

		$split = self::splitPath((string) $job->getPath());
		if ($split === null) {
			return new DataResponse(['message' => 'job path is not <user>/files/<relative>'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		[$owner, $relative] = $split;

		// php://input, not a framework parameter: an OCR'd scan can be tens of
		// megabytes and buffering it into a PHP string doubles that in memory.
		$body = fopen('php://input', 'rb');
		if ($body === false) {
			return new DataResponse(['message' => 'cannot read the request body'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		try {
			// The ladder, before the write: an unchanged etag or identical
			// bytes may pass; a genuinely changed source must not be written
			// over — its result is stashed for the owner to decide on.
			if ($this->writeConflict($job)) {
				return $this->stashConflict($id, $job, $body);
			}
			// Second look, immediately before the bytes move. The ladder above
			// decided on a snapshot that can be seconds old — hashing a large
			// source takes seconds — and the gap between that comparison and
			// this write is exactly where a mid-run user edit landed in
			// production and was overwritten by the result. Re-run the same
			// ladder on the file as it is NOW: a source that moved in the gap
			// takes the stash path above — no bytes touched, the job closes
			// as a terminal skip_source_changed_result_saved.
			//
			// Honest limit: Nextcloud has no atomic etag-conditional write, so
			// this cannot be a true compare-and-swap. The window narrows to
			// the final milliseconds between this check and replace() below;
			// a write landing inside that residue can still slip through, and
			// the file versions remain the backstop for it.
			if ($this->writeConflict($job)) {
				return $this->stashConflict($id, $job, $body);
			}
			// Our own write must pass the wrapper our own lock armed: inside
			// the app's lock scope it is the owner's work, outside it our own
			// lock would refuse it.
			$lockNode = $this->locks?->nodeFor($job->getFileId());
			$written = $lockNode !== null && $this->locks !== null
				? $this->locks->runInScope($lockNode, (string) $job->getClaimToken(), fn (): array => $this->files->replace($owner, $relative, $body))
				: $this->files->replace($owner, $relative, $body);
		} catch (NotFoundException) {
			// Degraded result, by design: the file was moved or deleted while
			// the worker held the job. A 404 tells the worker the bytes have
			// nowhere to go, so it closes the row instead of retrying.
			return new DataResponse(['message' => 'file no longer exists'], Http::STATUS_NOT_FOUND);
		} catch (NotPermittedException $exc) {
			// Named permanent result: the helper logs the refusal and tells
			// the worker not to retry bytes the folder will never accept.
			return $this->resultWriteRefused($id, $exc);
		} finally {
			if (is_resource($body)) {
				fclose($body);
			}
		}

		// Re-arm the ladder: the etag on disk is now our own write's etag,
		// and recognising it is what keeps a retried upload of the same
		// result idempotent instead of a false conflict. A failure here only
		// downgrades that convenience; the write itself has already landed.
		try {
			$this->jobStore->armWrittenEtag($id, $written['etag']);
		} catch (\Throwable $rearmFailed) {
			$this->logger->warning('ocrflow: job ' . $id . ' wrote back but written_etag was not re-armed: ' . $rearmFailed->getMessage());
		}

		// Verdict at birth: the bytes on disk were just written by us, so
		// the ledger records the produced file (same file_id, NEW etag) as
		// settled — status `skipped`, reason `skip_ocred_by_ocrflow`, engine
		// and engine_version as facts, no bar comparison here. Without
		// this, the next scan of the file re-queues work we just paid for
		// (the 8135 loop). A ledger failure must not fail the write-back
		// the user already has: log, continue.
		$fileId = $job->getFileId();
		if ($fileId !== null) {
			try {
				$this->settlement->settleProduced(
					$fileId,
					(string) $job->getPath(),
					$written['size'],
					$written['etag'],
					$this->nullableString('engine') ?? $job->getEngine(),
					$this->nullableString('engine_api'),
					$this->nullableString('engine_runtime_name'),
					$this->engineRuntimeVersion(),
					$this->engineModel(),
					isset($written['sha256']) ? (string) $written['sha256'] : null,
					isset($written['mtime']) ? (int) $written['mtime'] : null,
					stampVersion: $this->nullableString('stamp_version'),
					stampInputSha256: $this->nullableString('input_sha256'),
					stampProducedAt: $this->nullableString('produced_at'),
				);
			} catch (\Throwable $e) {
				$this->logger->warning('ocrflow: job ' . $id . ' wrote back but the ledger settle failed: ' . $e->getMessage());
			}
		}

		return new DataResponse([
			'id' => $id,
			'size' => $written['size'],
			'etag' => $written['etag'],
			'file_id' => $written['file_id'],
		]);
	}

	/**
	 * Store a *new* file next to the job's file, named by the worker.
	 *
	 * The worker never supplies a path — only a name — because a path from a
	 * caller that holds nothing but a shared secret is exactly the bug class
	 * Nextcloud fixed in GHSA-273v-9h7x-p68v (``newFile()`` creating paths
	 * outside the user's own space). The directory comes from the job; the name
	 * is validated here; the collision rule is ours, not the caller's.
	 *
	 * Used by the image -> PDF branch: the original photo stays untouched and
	 * the searchable PDF appears beside it.
	 */
	#[PublicPage]
	public function resultFile(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		$job = $this->jobStore->getById($id);
		if (($refused = $this->claimGuard($id, $job)) !== null) {
			return $refused;
		}

		$split = self::splitPath((string) $job->getPath());
		if ($split === null) {
			return new DataResponse(['message' => 'job path is not <user>/files/<relative>'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		[$owner, $relative] = $split;

		// The ladder, before the write: an unchanged etag or identical bytes
		// may pass; a genuinely changed source must not receive the result
		// beside the newer version — its bytes are stashed for the owner to
		// decide on, and nothing is trashed.
		if ($this->writeConflict($job)) {
			$body = fopen('php://input', 'rb');
			if ($body === false) {
				return new DataResponse(['message' => 'cannot read the request body'], Http::STATUS_INTERNAL_SERVER_ERROR);
			}
			try {
				return $this->stashConflict($id, $job, $body);
			} finally {
				if (is_resource($body)) {
					fclose($body);
				}
			}
		}

		$directory = dirname($relative);
		$directory = $directory === '.' ? '' : $directory . '/';

		$requested = (string) $this->request->getParam('name', '');
		if ($requested === '') {
			$requested = pathinfo($relative, PATHINFO_FILENAME) . '.pdf';
		}
		// A name may not select a directory: separators are how a caller would
		// walk out of the job's folder.
		if (str_contains($requested, '/') || str_contains($requested, '\\')) {
			return new DataResponse(['message' => 'name may not contain a path'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$body = fopen('php://input', 'rb');
		if ($body === false) {
			return new DataResponse(['message' => 'cannot read the request body'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		try {
			// Second look, immediately before the bytes land: the same re-check
			// putFile() runs before replace(). The ladder above may have passed
			// on a snapshot that is seconds old (hashing a large source takes
			// seconds), and a source the user replaced inside that gap must
			// not receive this result — nor be trashed for it: the trash below
			// runs only after createBeside() succeeds, so a failed re-check
			// never trashes a source the user just replaced. Nextcloud has no
			// atomic etag-conditional write, so this narrows the window to the
			// final milliseconds rather than closing it; the file versions
			// remain the backstop for that residue.
			if ($this->writeConflict($job)) {
				return $this->stashConflict($id, $job, $body);
			}
			$stored = $this->files->createBeside($owner, $relative, $requested, $body);
		} catch (NotFoundException) {
			// Degraded result, by design: the target folder vanished while the
			// job ran. A 404 closes the job as "source gone" rather than retrying
			// a write that can never land.
			return new DataResponse(['message' => 'target folder no longer exists'], Http::STATUS_NOT_FOUND);
		} catch (NotPermittedException $exc) {
			// Named permanent result: the helper logs the refusal and tells
			// the worker not to retry bytes the folder will never accept.
			return $this->resultWriteRefused($id, $exc);
		} catch (\InvalidArgumentException $exc) {
			// Degraded result, by design: the worker asked for a name we refuse
			// (a path, a traversal). The validation message is the answer, and
			// 422 tells the worker not to retry the same request.
			return new DataResponse(['message' => $exc->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} finally {
			if (is_resource($body)) {
				fclose($body);
			}
		}

		// Verdict at birth, image branch: the produced PDF is a file this
		// app just wrote, so its identity (file_id + etag) goes to the
		// ledger as settled before anyone can ask about it — the upload
		// listener and the next scan both find the answer already there,
		// instead of queueing the file we just produced (the 8135 loop).
		// Same failure rule as `putFile`: the write-back already succeeded,
		// so a ledger failure is logged, not thrown at the worker.
		try {
			$this->settlement->settleProduced(
				(int) $stored['file_id'],
				(string) $stored['path'],
				$stored['size'],
				$stored['etag'],
				$this->nullableString('engine') ?? $job->getEngine(),
				$this->nullableString('engine_api'),
				$this->nullableString('engine_runtime_name'),
				$this->engineRuntimeVersion(),
				$this->engineModel(),
				null,
				null,
				$job->getFileId(),
				true,
				$this->nullableString('stamp_version'),
			);
		} catch (\Throwable $e) {
			$this->logger->warning('ocrflow: job ' . $id . ' stored a result file but the ledger settle failed: ' . $e->getMessage());
		}

		// The trash of a converted source runs HERE, after a successful
		// `createBeside()` and under the ladder — not from `result()` after
		// the fact: only now has the app proved the produced file landed
		// beside the version it was queued for. A conflicting source never
		// reaches this line (it was stashed above).
		$this->trashConvertedSource($id);

		return new DataResponse([
			'id' => $id,
			'name' => $stored['name'],
			'path' => $stored['path'],
			'file_id' => $stored['file_id'],
			'etag' => $stored['etag'],
		]);
	}

	/**
	 * A write the app is not allowed to perform: name the permanent fix.
	 *
	 * A 403 would be read as a bad worker secret and a 422 as a malformed
	 * request; both send the operator to the wrong place. 500 is the truthful
	 * server-side refusal, and `error_result_write_failed` says the folder or
	 * its ownership must be fixed before a rescan can land.
	 */
	private function resultWriteRefused(int $id, NotPermittedException $exc): DataResponse
	{
		$this->logger->error(
			'ocrflow: job ' . $id . ' could not store the result: ' . $exc->getMessage()
		);
		return new DataResponse([
			'message' => 'the result could not be saved',
			'reason_code' => 'error_result_write_failed',
		], Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/**
	 * `/<user>/files/<relative>` — the form Nextcloud itself stores.
	 *
	 * Public and static on purpose: the parsing rules are the one part of the
	 * bytes path that can be tested without a filesystem.
	 */
	public static function splitPath(string $path): ?array
	{
		$parts = explode('/', ltrim($path, '/'), 3);
		if (count($parts) !== 3 || $parts[0] === '' || $parts[1] !== 'files' || $parts[2] === '') {
			return null;
		}
		return [$parts[0], $parts[2]];
	}

	/**
	 * The claim guard: only the worker that holds this job's claim token may
	 * act on it. Every endpoint that touches a claimed job (bytes in, bytes
	 * out, result, failure) calls this right after the 404 check.
	 *
	 * A refusal is a 409 with the machine code in the body and a log line —
	 * both are new. Until now a stale result was discarded *silently* (200,
	 * `applied: false`, nothing logged) and `/file` checked only the shared
	 * secret, so any secret holder could read any job's bytes by id.
	 *
	 * Only outcome reports (`result`, `failure`) get the idempotent 200 for
	 * an already-settled row: resending a lost report is the worker's only
	 * recovery. Byte download and write paths must instead see the 409
	 * stale-claim refusal, so they never mistake a JSON envelope for a PDF.
	 */
	private function claimGuard(int $id, ?Job $job, bool $settledIsSuccess = false): ?DataResponse
	{
		$token = (string) $this->request->getHeader(Application::CLAIM_HEADER);
		if ($job === null) {
			return new DataResponse(['message' => 'no such job'], Http::STATUS_NOT_FOUND);
		}
		// Already settled: the worker's report arrived, the app wrote it, and
		// the answer was lost in a 502 or a restart. Re-sending the same report
		// must succeed — a retry is the worker's only defence against a lost
		// answer, and the work is already recorded whichever worker reported it.
		if (
			$settledIsSuccess
			&& in_array($job->getStatus(), [JobStore::STATUS_DONE, JobStore::STATUS_SKIPPED, JobStore::STATUS_ERROR], true)
		) {
			return new DataResponse([
				'id' => $id,
				'status' => $job->getStatus(),
				'applied' => false,
				'already_settled' => true,
			]);
		}
		if (
			$job->getStatus() !== JobStore::STATUS_CLAIMED
			|| $job->getClaimToken() === null
			|| $token === ''
			|| !hash_equals($job->getClaimToken(), $token)
		) {
			$this->logger->warning(
				'ocrflow: job ' . $id . ' refused: the claim reference is stale or wrong '
				. '(error_worker_job_reference_stale); nothing was written'
			);
			return new DataResponse([
				'message' => 'this claim is no longer yours to act on; stop work on this job and do not retry',
				'reason_code' => 'error_worker_job_reference_stale',
			], Http::STATUS_CONFLICT);
		}
		return null;
	}

	#[PublicPage]
	public function claim(): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		// A file being edited right now is not work. The claim loop skips such
		// a job (its row stays `queued`: no attempt is burned) and lets the
		// next candidate have the turn; all-locked answers "nothing to do".
		// The gate walks a batch of candidates: claim the row first, then take
		// the lock under an owner derived from that claim token. Two OCR runs
		// therefore never share a re-entrant owner, and a stale run's cleanup
		// cannot delete the replacement run's lock.
		$job = null;
		$node = null;
		$skipIds = $this->skipIdsParam();
		foreach ($this->jobStore->queuedIds(self::CLAIM_CANDIDATES, $skipIds) as $candidateId) {
			$candidate = $this->jobStore->claimById($candidateId, $this->workerName(), $this->workerId());
			if ($candidate === null) {
				continue;   // someone else got it between the list and the update
			}
			$candidateNode = $this->locks?->nodeFor($candidate->getFileId());
			if ($candidateNode !== null && $this->locks !== null && !$this->locks->lockForRun($candidateNode, (string) $candidate->getClaimToken())) {
				// Someone is in the file: give the claim straight back. The row
				// stays queued, no attempt is spent, the next candidate runs.
				$this->jobStore->release((int) $candidate->getId(), (string) $candidate->getClaimToken(), true);
				continue;
			}
			$job = $candidate;
			$node = $candidateNode;
			break;
		}
		if ($job === null) {
			// Nothing claimable: empty queue, or every candidate is being edited.
			return new DataResponse(null, Http::STATUS_NO_CONTENT);
		}

		// The baseline the write ladder compares against: the etag AFTER the
		// lock, because taking a lock rewrites the file's etag. A failed
		// bookkeeping write releases both — no lock may outlive its claim.
		if ($node !== null && $this->locks !== null) {
			// A rename keeps file_id but invalidates the enqueue-time path.
			// Refresh it from the claimed node before the worker sees the job.
			$currentPath = $node->getPath();
			$runPath = $currentPath !== '' && $currentPath !== $job->getPath() ? $currentPath : null;
			if ($runPath !== null) {
				$job->setPath($runPath);
			}
			$split = self::splitPath((string) $job->getPath());
			$runEtag = $split !== null ? $this->locks->freshEtag($split[0], $split[1]) : null;
			$booked = false;
			if ($runEtag !== null) {
				$booked = $runPath === null
					? $this->jobStore->setRunEtag((int) $job->getId(), (string) $job->getClaimToken(), $runEtag)
					: $this->jobStore->setRunEtag((int) $job->getId(), (string) $job->getClaimToken(), $runEtag, $runPath);
			}
			if ($runEtag === null || !$booked) {
				$this->locks->releaseForRun($node, (string) $job->getClaimToken());
				$this->jobStore->release((int) $job->getId(), (string) $job->getClaimToken(), true);
				return new DataResponse(['message' => 'claim bookkeeping failed'], Http::STATUS_INTERNAL_SERVER_ERROR);
			}
		}

		// A claim is ownership only. The worker downloads the file, counts
		// the pages it will actually OCR, and POSTs /book with that exact
		// number before the engine may run. Booking an estimate here would
		// charge pages the document may not have, or charge one page for a
		// whole document and leave the rest of the run unaccounted.
		return new DataResponse($job->toApi());
	}

	/**
	 * Reserve the exact page count the worker counted, before the engine runs.
	 *
	 * A claim owns the document but books nothing. The worker downloads it,
	 * reads the real page tree with PyMuPDF, and calls this once. 200 with
	 * `wait=budget` means the day is spent and the job stays queued; the
	 * worker releases the claim without burning an attempt and skips it for
	 * the rest of the UTC day.
	 */
	#[PublicPage]
	public function book(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		$job = $this->jobStore->getById($id);
		if ($job === null) {
			return new DataResponse(['message' => 'no such job'], Http::STATUS_NOT_FOUND);
		}
		$token = (string) $this->request->getHeader(Application::CLAIM_HEADER);
		if (
			$job->getStatus() !== JobStore::STATUS_CLAIMED
			|| $job->getClaimToken() === null
			|| $token === ''
			|| !hash_equals($job->getClaimToken(), $token)
		) {
			return new DataResponse([
				'message' => 'this claim is no longer yours to book',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_CONFLICT);
		}
		$pages = $this->nullableInt('pages');
		if ($pages === null || $pages < 1) {
			return new DataResponse(['message' => 'pages must be a positive integer'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if ($this->spend === null) {
			return new DataResponse(['message' => 'spending is not configured'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		$attempts = (int) $job->getAttempts();
		$state = $this->spend->runState($id, $attempts);
		$existing = $this->spend->bookingUnits($id, $attempts);
		if ($state === 'spent') {
			return new DataResponse([
				'message' => 'this run already has a closed spend row',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_CONFLICT);
		}
		if ($state === 'reserved' && $existing !== null) {
			if ($existing !== $pages) {
				return new DataResponse([
					'message' => 'this run is already booked for a different page count',
					'reason_code' => 'error_worker_booking_mismatch',
				], Http::STATUS_UNPROCESSABLE_ENTITY);
			}
			return new DataResponse(['id' => $id, 'booked' => $existing, 'already' => true]);
		}
		$uid = UserScope::ownerOf($job->getPath()) ?? 'unknown';
		if (!$this->spend->reserveForRun($uid, $id, $attempts, $pages)) {
			return new DataResponse(['wait' => 'budget'], Http::STATUS_OK);
		}
		$stored = $this->spend->bookingUnits($id, $attempts);
		if ($stored === null) {
			// `reserveForRun()` said yes but there is no active row to point
			// at. Never invent `booked` from the request: the engine would
			// run against a number the books do not hold.
			return new DataResponse([
				'message' => 'the booking did not persist an active reservation',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_CONFLICT);
		}
		if ($stored !== $pages) {
			return new DataResponse([
				'message' => 'this run is already booked for a different page count',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(['id' => $id, 'booked' => $stored, 'already' => false]);
	}

	/**
	 * A worker registers once at startup: its name and its own version, and
	 * back comes the registry row id it heartbeats with. Same secret gate as
	 * the rest of the worker plane — the registry is identity for claims,
	 * not authentication (a stolen secret can still register; see the plan).
	 */
	#[PublicPage]
	public function workerRegister(): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		$id = $this->workers->register($this->workerName(), $this->nullableString('version'));
		return new DataResponse(['id' => $id]);
	}

	/**
	 * One beat: `last_seen_at` = now. A 404 means the row was pruned (the
	 * worker was down past the staleness budget); the caller must register
	 * again — silently retrying the heartbeat against a gone row is the
	 * spin the false answer prevents.
	 */
	#[PublicPage]
	public function workerHeartbeat(): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		$id = $this->workerId();
		if ($id === null) {
			return new DataResponse(['message' => 'X-OcrFlow-Worker-Id is required; register first'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if (!$this->workers->heartbeat($id)) {
			return new DataResponse(['message' => 'unknown worker id; register again'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['id' => $id, 'seen' => true]);
	}

	/**
	 * How many slots the worker may run right now.
	 *
	 * The worker asks between jobs and resizes its pool. Worker plane, not
	 * admin plane: the process that needs the number is the one that cannot
	 * hold a session, and the number itself is not a secret — it is the
	 * operator's instruction, written by `occ ocrflow:slots` or the settings
	 * page and read here by the only caller that acts on it.
	 */
	#[PublicPage]
	public function workerSlots(): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		return new DataResponse(['slots' => $this->slotsPolicy()->current()]);
	}

	/**
	 * The registry row id, when this caller registered. Optional on `claim`:
	 * a claim without one is recovered by the first reconcile tick (its
	 * holder is unknown, therefore presumed dead).
	 */
	private function workerId(): ?int
	{
		$raw = (string) $this->request->getHeader(Application::WORKER_ID_HEADER);
		return $raw === '' || !ctype_digit($raw) ? null : (int) $raw;
	}

	#[PublicPage]
	public function result(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		// A job whose result was stashed is already closed: the stash (see
		// `stashConflict`) finished it `skipped` and cleared its claim, so
		// the worker's follow-up result call arrives holding a stale claim
		// reference. Answer it terminally — the worker must not retry —
		// while doing nothing: no `done`, no trash, no ledger verdict. The
		// decision about the stashed artifact belongs to the owner.
		$job = $this->jobStore->getById($id);
		if ($job !== null && $this->resultAlreadyStashed($job)) {
			return new DataResponse([
				'id' => $id,
				'status' => JobStore::STATUS_SKIPPED,
				'applied' => true,
				'message' => 'the result was stashed: the source changed while the job ran',
			]);
		}
		// The claim token gates everything below: a worker without the
		// token gets the 409 and writes nothing anywhere.
		if (($refused = $this->claimGuard($id, $job, true)) !== null) {
			return $refused;
		}
		$claimToken = (string) $this->request->getHeader(Application::CLAIM_HEADER);

		// A worker may legitimately decide that a file needs no work: a
		// born-digital PDF, a photo that is not a document. That is not an error,
		// so it is not reported as one — but it is also not "done", because no
		// text layer was produced. One status per outcome, whitelisted here so a
		// worker cannot invent one that the UI has no words for.
		$status = $this->nullableString('status') ?? JobStore::STATUS_DONE;
		if (!in_array($status, [JobStore::STATUS_DONE, 'skipped'], true)) {
			$status = JobStore::STATUS_DONE;
		}
		if (
			$status === JobStore::STATUS_DONE
			&& $this->spend !== null
			&& $job !== null
			&& $this->spend->bookingUnits($id, (int) $job->getAttempts()) === null
		) {
			return new DataResponse([
				'message' => 'this run has no active booking; refuse to record a done result',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_CONFLICT);
		}

		$reasonCode = $this->reasonCodeParam();
		if ($reasonCode === null) {
			// A worker that predates the verdict codes reports the classifier's
			// verdict as prose only. The app knows the mapping, so the row
			// still gets a code: a terminal decision with no code is
			// indistinguishable from "nobody decided".
			$reasonCode = $this->retryPolicy->verdictCode($this->nullableString('reason'));
		}
		$decision = $this->retryPolicy->decide($reasonCode, $this->retryableParam());
		if ($decision['agrees'] === false) {
			$this->logger->warning('ocrflow: job ' . $id . ' worker retryable hint disagreed with policy for "' . (string) $reasonCode . '"; policy wins');
		}
		$applied = $this->settlement->finish($id, [
			'status' => $status,
			'reason' => $this->nullableString('reason'),
			'reason_code' => $reasonCode,
			'retryable' => $reasonCode === null ? null : $decision['retryable'],
			'engine' => $this->nullableString('engine'),
			'engine_api' => $this->nullableString('engine_api'),
			'engine_runtime_name' => $this->nullableString('engine_runtime_name'),
			'engine_runtime_version' => $this->engineRuntimeVersion(),
			'engine_model' => $this->engineModel(),
			'engine_version' => $this->engineRuntimeVersion() ?? $this->engineModel(),
			'pages' => $this->nullableInt('pages'),
			'chars' => $this->nullableInt('chars'),
			'stamp_version' => $this->nullableString('stamp_version'),
			'foreign_source' => $this->nullableString('foreign_source'),
			'stage_events' => $this->stageEventsParam(),
		], $claimToken);
		// ``applied: false`` means this worker no longer holds the claim (its
		// claim was recovered and re-claimed elsewhere). Not an error: the job
		// is someone else's now, and the result was correctly discarded.
		return new DataResponse(['id' => $id, 'status' => $status, 'applied' => $applied]);
	}

	/**
	 * Move the source image of a finished image→PDF conversion to the trash.
	 *
	 * Failure policy: a leftover image is acceptable, a failed job is not.
	 * The PDF already exists and is valid, so a trash failure is logged and
	 * the job stays ``done``.
	 */
	private function trashConvertedSource(int $id): void
	{
		if (!$this->flagParam('source_converted')) {
			return;
		}

		$job = $this->jobStore->getById($id);
		if ($job === null) {
			$this->logger->warning('ocrflow: job ' . $id . ' reported a converted source but the job is gone; nothing to trash');
			return;
		}
		$jobPath = (string) $job->getPath();
		$split = self::splitPath($jobPath);
		if ($split === null) {
			$this->logger->warning('ocrflow: job ' . $id . ' has an unusable path; not trashing the source');
			return;
		}
		[$owner, $relative] = $split;

		// The path the worker reported must be the job's own source. A
		// worker is not allowed to name a file of its own choosing: that
		// would turn the shared secret into a delete-anything capability.
		$reported = $this->nullableString('source_path');
		if ($reported !== null && $reported !== $jobPath) {
			$this->logger->warning('ocrflow: job ' . $id . ' reported source "' . $reported . '" which is not its own path; not trashing');
			return;
		}

		// Never trash the file the conversion produced. If the source and
		// the result are the same path, trashing it would remove the PDF.
		$result = $this->nullableString('result_path');
		if ($result !== null && $result === $jobPath) {
			$this->logger->warning('ocrflow: job ' . $id . ' reported its result at the source path; not trashing');
			return;
		}

		try {
			// The source is under OUR run lock. Outside the app's lock scope
			// the wrapper refuses this delete — our own lock would stop our own
			// cleanup. Inside it, the delete is the owner's work, as it is.
			$lockNode = $this->locks?->nodeFor($job->getFileId());
			if ($lockNode !== null && $this->locks !== null) {
				$this->locks->runInScope($lockNode, (string) $job->getClaimToken(), fn () => $this->files->trashSource($owner, $relative));
			} else {
				$this->files->trashSource($owner, $relative);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('ocrflow: job ' . $id . ' succeeded but the source image could not be moved to the trash: ' . $e->getMessage());
		}
	}

	/**
	 * The write-time ladder: may this job's result be written to its source?
	 *
	 * Rung 1 — the etag recorded at enqueue still matches the file's
	 * current etag: the version on disk is the version the job was queued
	 * for. Write.
	 *
	 * Rung 1b — the etag is the one OUR OWN earlier write left behind
	 * (`written_etag`, re-armed after every write): a retried upload of
	 * the same result, not a conflict. Write.
	 *
	 * Rung 2 — the etag moved but the content hash did not: the bytes on
	 * disk are the bytes the worker received (`file()` hashed them while
	 * streaming), so whatever moved the etag did not change the source.
	 * Write. This is the rung the old guard lacked: on the in-place path
	 * our own `putFile` write changed the etag first, and the guard fired
	 * on our own write.
	 *
	 * Otherwise — the bytes differ (or a legacy row cannot prove they do
	 * not) — the result must not be written: the caller stashes it
	 * (Part C) and closes the job `skipped` with
	 * `skip_source_changed_result_saved`.
	 *
	 * Nothing to compare is not a conflict: a legacy row with no etag, or
	 * a source that is gone (null current etag — the write path reports
	 * the 404), keeps the write.
	 */
	private function writeConflict(Job $job): bool
	{
		// The guard is about ONE file: the source the run was based on. The
		// caller's target may be a fresh sidecar (`name=out.pdf`) that has no
		// etag and no history — guarding that answers "no conflict" for the
		// very write it must protect.
		$split = self::splitPath((string) $job->getPath());
		if ($split === null) {

			return false;
		}
		[$owner, $relative] = $split;

		// The baseline the run reads against: the etag AFTER the run lock was
		// taken. Taking a lock rewrites the file's etag, so the intake etag is
		// already stale by the time the worker asks to write — comparing it
		// would stash every single result.
		$jobEtag = $job->getRunEtag() ?? $job->getEtag();
		if ($jobEtag === null || $jobEtag === '') {

			return false;
		}
		$current = $this->files->currentEtag($owner, $relative);
		if ($current === null || $current === $jobEtag) {

			return false;
		}
		$written = $job->getWrittenEtag();
		if ($written !== null && $written !== '' && $current === $written) {

			return false;
		}
		$sourceHash = $job->getSourceSha256();
		if ($sourceHash !== null && $sourceHash !== '') {
			$currentHash = $this->files->contentSha256($owner, $relative);
			if ($currentHash !== null && hash_equals($sourceHash, $currentHash)) {

				return false;
			}
		}

		return true;
	}

	/**
	 * Does this job's file version already have a pending stashed result?
	 *
	 * `result()` asks this before its claim guard: the stash closed the
	 * job terminally, so the follow-up result call arrives holding a stale
	 * claim reference — and must be answered, not refused.
	 */
	private function resultAlreadyStashed(Job $job): bool
	{
		if ($this->pendingResults === null || $job->getFileId() === null) {
			return false;
		}
		try {
			return $this->pendingResults->hasPending($job->getFileId(), $job->getEtag());
		} catch (\Throwable $e) {
			// The store being unreachable must not wedge the queue: fall
			// through to the claim guard, which answers a terminal job's
			// stale claim reference with the usual 409.
			$this->logger->warning('ocrflow: could not check for a stashed result on job ' . (string) $job->getId() . ': ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * A genuine write-time conflict: save the result aside (never write it
	 * over the newer version), close the job as a terminal skip with the
	 * `skip_source_changed_result_saved` code, and answer the worker with
	 * the existing terminal-skip shape so it does not retry.
	 *
	 * The stash itself is best-effort on purpose: an appdata failure loses
	 * the result (the old behaviour) but must not lose the newer version
	 * on disk, and the job still closes.
	 *
	 * @param resource $body the worker's upload
	 */
	private function stashConflict(int $id, Job $job, $body): DataResponse
	{
		$claimToken = (string) $this->request->getHeader(Application::CLAIM_HEADER);

		$stashed = false;
		if ($this->pendingResults !== null && $job->getFileId() !== null) {
			try {
				$this->pendingResults->stash(
					$job->getFileId(),
					$job->getEtag(),
					$body,
					$this->nullableString('engine') ?? $job->getEngine(),
					$this->nullableString('engine_api'),
					$this->nullableString('engine_runtime_name'),
					$this->engineRuntimeVersion(),
					$this->engineModel(),
					$this->nullableInt('pages'),
				);
				$stashed = true;
			} catch (\Throwable $e) {
				$this->logger->warning('ocrflow: job ' . $id . ' conflicted and the result could not be stashed: ' . $e->getMessage());
			}
		} else {
			$this->logger->warning('ocrflow: job ' . $id . ' conflicted but there is no pending-results store; the result is dropped');
		}

		$this->logger->warning('ocrflow: job ' . $id . ' skipped: the source file changed while the job ran (skip_source_changed_result_saved)'
			. ($stashed ? '; the result was stashed for the owner to decide' : '; the result was not saved'));

		$applied = $this->settlement->finish($id, [
			'status' => JobStore::STATUS_SKIPPED,
			// The column is varchar(64): the detail lives in the code, the
			// pending row and the log line, not in the reason text.
			'reason' => 'the source changed; the result was stashed for the owner',
			'reason_code' => 'skip_source_changed_result_saved',
			'retryable' => false,
			'engine' => $this->nullableString('engine'),
			'engine_api' => $this->nullableString('engine_api'),
			'engine_runtime_name' => $this->nullableString('engine_runtime_name'),
			'engine_runtime_version' => $this->engineRuntimeVersion(),
			'engine_model' => $this->engineModel(),
			'engine_version' => $this->engineRuntimeVersion() ?? $this->engineModel(),
			'pages' => $this->nullableInt('pages'),
			'stage_events' => $this->stageEventsParam(),
		], $claimToken);

		return new DataResponse([
			'id' => $id,
			'status' => JobStore::STATUS_SKIPPED,
			'applied' => $applied,
			'stashed' => $stashed,
		]);
	}

	/**
	 * Extend the lease on a job this worker is still working on.
	 *
	 * The lease is what recovery reads, so a worker on a long PDF keeps it by
	 * renewing, and a worker that dies simply stops. A false answer means the
	 * claim is no longer this worker's: stop, because the result would be
	 * refused anyway.
	 */
	#[PublicPage]
	public function renew(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		$job = $this->jobStore->getById($id);
		if ($job === null) {
			return new DataResponse(['message' => 'no such job'], Http::STATUS_NOT_FOUND);
		}
		$token = (string) $this->request->getHeader(Application::CLAIM_HEADER);
		$renewed = $this->jobStore->renewClaim($id, $token);
		return new DataResponse(
			['id' => $id, 'renewed' => $renewed],
			$renewed ? Http::STATUS_OK : Http::STATUS_CONFLICT,
		);
	}

	/**
	 * Give a claim back without a verdict.
	 *
	 * The worker calls this when it cannot report an outcome: its report got a
	 * 5xx and the retries ran out. Without it the row waits out the lease and
	 * the slot sits idle on work nobody is doing.
	 */
	#[PublicPage]
	public function release(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}
		$job = $this->jobStore->getById($id);
		if ($job === null) {
			return new DataResponse(['message' => 'no such job'], Http::STATUS_NOT_FOUND);
		}
		$token = (string) $this->request->getHeader(Application::CLAIM_HEADER);
		$withoutAttempt = $this->request->getParam('without_attempt', '') === '1';
		if ($withoutAttempt && $this->spend?->bookingUnits($id, (int) $job->getAttempts()) !== null) {
			// A run that holds a reservation has already been handed to an
			// engine path; giving it back without an attempt would make the
			// day's books disagree with the queue. The budget refusal happens
			// before /book, so it arrives here with no active booking.
			return new DataResponse([
				'message' => 'this run still holds a booking; release it with an attempt',
				'reason_code' => 'error_worker_booking_mismatch',
			], Http::STATUS_CONFLICT);
		}
		$released = $this->jobStore->release($id, $token, $withoutAttempt);
		if ($released) {
			// A claim given back is a run that never spent: the day gets its
			// units back the moment the run is not going to happen. A budget
			// release never booked, so there is nothing to give back.
			if (!$withoutAttempt) {
				$this->spend?->releaseForRun($id, (int) $job->getAttempts());
			}
			// The run is not going to happen: the file must not stay locked.
			if ($job->getFileId() !== null) {
				$this->locks?->releaseById($job->getFileId(), $token);
			}
		}
		return new DataResponse(
			['id' => $id, 'released' => $released],
			$released ? Http::STATUS_OK : Http::STATUS_CONFLICT,
		);
	}

	#[PublicPage]
	public function failure(int $id): DataResponse
	{
		if (($denied = $this->denyIfNotWorker()) !== null) {
			return $denied;
		}

		$job = $this->jobStore->getById($id);
		if (($refused = $this->claimGuard($id, $job, true)) !== null) {
			return $refused;
		}

		$error = (string) $this->request->getParam('error', '');
		$this->logger->warning('ocrflow: job ' . $id . ' failed: ' . $error);
		$reasonCode = $this->reasonCodeParam();
		$decision = $this->retryPolicy->decide($reasonCode, $this->retryableParam());
		if ($decision['agrees'] === false) {
			$this->logger->warning('ocrflow: job ' . $id . ' worker retryable hint disagreed with policy for "' . (string) $reasonCode . '"; policy wins');
		}
		$applied = $this->settlement->finish($id, [
			'status' => JobStore::STATUS_ERROR,
			'reason' => $this->nullableString('reason'),
			'reason_code' => $reasonCode,
			'retryable' => $reasonCode === null ? null : $decision['retryable'],
			'error' => $error === '' ? null : $error,
			'stage_events' => $this->stageEventsParam(),
		], (string) $this->request->getHeader(Application::CLAIM_HEADER));
		return new DataResponse([
			'id' => $id,
			'status' => JobStore::STATUS_ERROR,
			'applied' => $applied,
		]);
	}

	/**
	 * The worker may only report codes from the closed vocabulary. Anything
	 * else is recorded under the canonical name for that fact --
	 * `error_worker_sent_unknown_code` -- so the row's needs_fix verdict
	 * decides it. The legacy `unknown` spelling is a READ name for old rows:
	 * writing it here would hand the row the frozen legacy retry answer
	 * (`LEGACY_RETRYABLE['unknown'] === true`) and a version skew would be
	 * retried, which a second attempt cannot fix.
	 */
	private function reasonCodeParam(): ?string
	{
		$code = $this->nullableString('reason_code');
		if ($code === null) {
			return null;
		}
		if (!$this->retryPolicy->isKnown($code)) {
			$this->logger->warning('ocrflow: worker reported unknown reason_code "' . $code . '"; recording ' . RetryPolicy::CODE_WORKER_SENT_UNKNOWN);
			return RetryPolicy::CODE_WORKER_SENT_UNKNOWN;
		}
		return $code;
	}

	/**
	 * The per-stage events the worker reported, decoded.
	 *
	 * The worker sends them as one JSON string inside the flat finish
	 * payload -- a flat dict of strings is what the queue endpoint accepts,
	 * and a nested array in a form-encoded body is a protocol question
	 * nobody needs to answer.
	 *
	 * A worker that predates this feature sends no such key at all, and a
	 * worker that sends something unparseable gets no stage rows rather
	 * than a broken request.
	 *
	 * @return array<int, mixed>|null
	 */
	private function stageEventsParam(): ?array
	{
		$raw = $this->request->getParam('stage_events');
		if ($raw === null || $raw === '') {
			return null;
		}
		if (is_array($raw)) {
			return $raw;
		}
		$decoded = json_decode((string) $raw, true);
		if (!is_array($decoded)) {
			$this->logger->warning('ocrflow: worker sent stage_events that are not a JSON list; they are ignored');
			return null;
		}
		return $decoded;
	}

	/**
	 * The worker's retryable opinion, recorded for the disagreement log. It is
	 * never obeyed: policy has one owner.
	 */
	private function retryableParam(): ?bool
	{
		$raw = $this->request->getParam('retryable', null);
		if ($raw === null || $raw === '') {
			return null;
		}
		return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
	}

	/**
	 * The name this caller claims as. Claim and finish must agree, or a worker
	 * whose stale claim was recovered cannot finish the job it lost — which is
	 * the point of the guard in Queue::finish().
	 */
	private function workerName(): string
	{
		$worker = (string) $this->request->getHeader(Application::WORKER_HEADER);
		return $worker === '' ? 'worker' : substr($worker, 0, 64);
	}

	/**
	 * Constant-time comparison, because the alternative leaks the secret one byte
	 * at a time to anyone who can measure a response.
	 */
	private function denyIfNotWorker(): ?DataResponse
	{
		$expected = (string) $this->config->getAppValue(Application::APP_ID, 'worker_secret', '');
		$given = (string) $this->request->getHeader(Application::WORKER_SECRET_HEADER);

		if ($expected === '') {
			// No secret configured means the app is not set up yet. Refusing is
			// the safe answer: an empty expected value must never authenticate.
			return new DataResponse(['message' => 'worker secret not configured'], Http::STATUS_UNAUTHORIZED);
		}
		if (!hash_equals($expected, $given)) {
			return new DataResponse(['message' => 'unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		return null;
	}

	private function slotsPolicy(): SlotsPolicy
	{
		return $this->slots ?? new SlotsPolicy($this->config);
	}

	private function nullableString(string $key): ?string
	{
		$value = $this->request->getParam($key);
		return $value === null || $value === '' ? null : (string) $value;
	}

	private function engineRuntimeVersion(): ?string
	{
		return $this->nullableString('engine_runtime_version');
	}

	private function engineModel(): ?string
	{
		return $this->nullableString('engine_model');
	}

	private function nullableInt(string $key): ?int
	{
		$value = $this->request->getParam($key);
		return $value === null || $value === '' ? null : (int) $value;
	}

	/**
	 * `skip_ids` is a bounded CSV of job ids this worker cannot afford today.
	 * The app leaves them queued and offers the next candidate instead.
	 *
	 * @return int[]
	 */
	private function skipIdsParam(): array
	{
		$raw = trim((string) $this->request->getParam('skip_ids', ''));
		if ($raw === '') {
			return [];
		}
		$ids = [];
		foreach (explode(',', $raw) as $part) {
			$id = (int) trim($part);
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}
		return array_slice(array_values($ids), 0, self::CLAIM_CANDIDATES);
	}

	/**
	 * A form-encoded boolean. The worker's payload is flat strings, so
	 * ``true`` arrives as ``"1"``, ``"true"`` or ``"yes"`` depending on
	 * which client sent it.
	 */
	private function flagParam(string $key): bool
	{
		$value = $this->request->getParam($key);
		if ($value === null || $value === '' || $value === false) {
			return false;
		}
		if (is_bool($value)) {
			return $value;
		}
		return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
	}
}
