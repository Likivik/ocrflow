<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Service;

use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\DiskFiles;
use OCA\OcrFlow\Storage\Ledger;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Psr\Log\LoggerInterface;

/**
 * One user's own attention rows: the needs_fix and Decide rows whose path is
 * under `/<uid>/files/`.
 *
 * The admin plane (AttentionController, OutcomesController) refuses every
 * non-admin, because those listings name other people's documents. That
 * refusal is right, and it left a normal user with instance-wide counts and
 * no way to see or retry their OWN failed files. This service is the
 * user-scoped reader and writer behind `GET /api/v1/mine` and
 * `POST /api/v1/mine/retry`.
 *
 * The scope is derived here, from the authenticated uid, and then applied by
 * the two readers it delegates to (Attention::list, Outcomes::list) — the
 * same query the admin pages run, narrowed, not a second implementation that
 * could drift. Every row is checked again on the way out, and every retry is
 * checked again before it runs: a listing and a retry can never disagree
 * about whose row it is.
 */
class Mine
{
	/** Never build more rows than this for one user in one request. */
	protected const MAX_ROWS = 200;

	/** The caller's file was moved to their trash bin. */
	public const DELETE_DONE = 'deleted';

	/** The id names no node in the caller's own folder. */
	public const DELETE_MISSING = 'missing';

	/** The node exists but is not inside the caller's `/<uid>/files/`. */
	public const DELETE_REFUSED = 'refused';

	/** The delete was attempted and failed for a reason that is not ownership or absence. */
	public const DELETE_FAILED = 'failed';

	public function __construct(
		private Attention $attention,
		private Outcomes $outcomes,
		private ?LoggerInterface $logger = null,
		private ?IRootFolder $rootFolder = null,
		private ?IUserMountCache $mountCache = null,
		private ?RetryPolicy $retryPolicy = null,
		// The rows that put a file on the worklist. Deleting the file must
		// delete them too, or the row survives the action that removed it.
		private ?JobStore $jobs = null,
		// Disk facts the ledger cannot know: a zero-byte source has no job,
		// so it would never reach the attention list through either query.
		private ?DiskFiles $diskFiles = null,
	) {
	}

	private function policy(): RetryPolicy
	{
		return $this->retryPolicy ??= new RetryPolicy();
	}

	/**
	 * The caller's own rows: needs_fix (a job that needs a human) and redo
	 * (a file worth re-OCRing), newest first.
	 *
	 * @return array{rows: list<array<string, mixed>>, total: int, cap: int}
	 */
	public function list(string $uid, int $limit, int $offset = 0, ?string $bucket = null, ?string $search = null, ?string $reason = null, ?string $foreignSource = null): array
	{
		$prefix = UserScope::prefixFor($uid);
		if ($prefix === '') {
			return ['rows' => [], 'total' => 0, 'counts' => ['all' => 0, 'needs_fix' => 0, 'redo' => 0, 'damaged' => 0, 'failed' => 0, 'empty' => 0, 'decide' => 0], 'cap' => $this->attention->cap(), 'facets' => self::facetsOf([])];
		}

		$limit = max(1, $limit);
		$offset = max(0, $offset);
		// Each side is asked for enough rows to page the merged list; the
		// global top (offset+limit) cannot contain a row outside a side's own
		// top (offset+limit), so this is exact, not a guess.
		//
		// The span is the FULL listing horizon, not just this page: the
		// facets and the filtered totals are counted over what the sides
		// return, so a page-sized span made the chips undercount (the tab
		// said 50 while the ledger held 71). MAX_ROWS stays the horizon for
		// both the paging and the counting, so they describe one world.
		$span = max(static::MAX_ROWS, $offset + $limit);

		$jobRows = [];
		// The tabs slice the job side by verdict: damaged = the permanent
		// answers, failed = the ones a retry can help. Each is its own query
		// over the same indexed columns, so a tab's rows and its total are
		// one answer — the same rule the actionable list already follows.
		$verdict = match ($bucket) {
			'damaged' => RetryPolicy::VERDICT_NEEDS_FIX,
			'failed' => RetryPolicy::VERDICT_WAIT,
			default => RetryPolicy::VERDICT_ACTIONABLE,
		};
		$jobResult = $this->attention->list($span, 0, null, $verdict, $prefix, $search);
		$jobFileIds = [];
		foreach ($jobResult['rows'] as $row) {
			// Actionable, not needs_fix: the list must contain the rows a retry
			// can help, or the Retry button has nowhere to appear.
			$jobRows[] = $this->row($row, 'job', $this->policy()->isRetryable((string) ($row['code'] ?? '')));
			$jobFileIds[(int) ($row['file_id'] ?? 0)] = true;
		}

		// A zero-byte file never enters the queue, so it has no job row to
		// carry it onto this list. The file fact is the row; Delete works on
		// the file id, and Retry has nothing to retry. Its total is needed
		// for the Empty tab even when the page itself is another bucket.
		$emptyTotal = 0;
		$wantEmptyRows = !in_array($bucket, ['redo', 'decide', 'damaged', 'failed'], true);
		if ($this->diskFiles !== null && $wantEmptyRows) {
			$empty = $this->diskFiles->emptyRows($uid, $span, 0, $search);
			$emptyTotal = (int) $empty['total'];
			foreach ($empty['rows'] as $row) {
				$fileId = (int) $row['file_id'];
				if (isset($jobFileIds[$fileId])) {
					continue;
				}
				$jobRows[] = $this->row([
					'id' => $fileId,
					'file_id' => $fileId,
					'path' => (string) $row['path'],
					'code' => 'error_source_file_zero_bytes',
					'text' => 'This file has no content (0 bytes).',
					'finished_at' => (int) $row['mtime'],
				], 'file', false);
			}
		}

		$redoRows = [];
		$redoResult = $this->outcomes->list('redo', $span, 0, null, $prefix, $search, $foreignSource);
		foreach ($redoResult['rows'] as $row) {
			$origin = is_string($row['origin'] ?? null) ? $row['origin'] : 'ledger';
			// A stashed result is a decision (apply / discard), not a retry:
			// the button would re-bill a file whose conflict is still open.
			$redoRows[] = $this->row($row, $origin, $origin !== 'stash');
		}

		// Facets come from the canonicalized base rows (aliases merge to one
		// key), and the filters run over the same base before paging, so the
		// heading, the facets and the rows describe the same world.
		$facets = self::facetsOf(array_merge($jobRows, $redoRows));
		$filtering = ($reason !== null && $reason !== '') || ($foreignSource !== null && $foreignSource !== '');
		$jobRows = self::filterRows($jobRows, $reason, $foreignSource);
		$redoRows = self::filterRows($redoRows, $reason, $foreignSource);
		// The redo side's filtered total is pushed into its own query, so
		// it counts the matching world, not this span. The rows call above
		// deliberately passes NO code filter: its rows feed the facets,
		// which must show every code's distribution, not just the active
		// filter. So the world total comes from a total-only call with the
		// reason and foreign filters both pushed down. The job side has no
		// same pushdown yet: its span count stands in until then.
		$jobTotal = $filtering ? count($jobRows) : (int) $jobResult['total'] + $emptyTotal;
		$redoTotal = $filtering
			? (int) $this->outcomes->list('redo', 1, 0, $reason, $prefix, $search, $foreignSource)['total']
			: (int) $redoResult['total'];

		// The four tab totals are world counts from their own queries; the
		// actionable job total excludes the zero-byte disk rows, so the Empty
		// tab's number is the disk count, not a subtraction. When the page's
		// own bucket was just queried, its answer is reused — the twin verdict
		// still needs its count.
		if ($bucket === 'damaged') {
			$damagedTotal = (int) $jobResult['total'];
			$failedTotal = $this->attention->list(0, 0, null, RetryPolicy::VERDICT_WAIT, $prefix, $search)['total'];
		} elseif ($bucket === 'failed') {
			$damagedTotal = $this->attention->list(0, 0, null, RetryPolicy::VERDICT_NEEDS_FIX, $prefix, $search)['total'];
			$failedTotal = (int) $jobResult['total'];
		} else {
			$damagedTotal = $this->attention->list(0, 0, null, RetryPolicy::VERDICT_NEEDS_FIX, $prefix, $search)['total'];
			$failedTotal = $this->attention->list(0, 0, null, RetryPolicy::VERDICT_WAIT, $prefix, $search)['total'];
		}
		$world = [
			'damaged' => $damagedTotal,
			'failed' => $failedTotal,
			'empty' => $emptyTotal,
			'decide' => (int) $redoResult['total'],
		];

		// The ownership predicate lives in the two queries (each side owns its
		// WHERE); no post-filter here — a row the count counted but the list
		// dropped is exactly the two-doors disease this replaces.
		$page = self::page(
			$jobRows,
			$jobTotal,
			$redoRows,
			$redoTotal,
			$bucket,
			$offset,
			$limit,
			$world,
		);

		return $page + ['cap' => $this->attention->cap(), 'facets' => $facets];
	}

	/**
	 * The pure core: merge two ordered sides, count them, page them.
	 *
	 * Everything the section shows is derivable from this one answer: the
	 * heading is `total`, the chips are `counts`, and the union of the pages
	 * is the list — the same rows the totals were taken over. The order is
	 * total (finished_at, id, origin), so a row cannot fall between two pages
	 * or appear on both.
	 *
	 * `$world` carries the four tab totals the caller counted over the whole
	 * worklist (the sides' queries already slice by verdict, so a tab's
	 * total is its own query's answer, never a span count). When a tab is
	 * the active bucket, its total IS the heading — a tab that claims
	 * "30 files" over a list of 12 rows is the old lie again.
	 *
	 * @param list<array<string, mixed>> $jobRows the needs_fix side, already ordered
	 * @param list<array<string, mixed>> $redoRows the redo side, already ordered
	 * @param array{damaged?: int, failed?: int, empty?: int, decide?: int} $world
	 * @return array{rows: list<array<string, mixed>>, total: int, counts: array{all: int, needs_fix: int, redo: int, damaged?: int, failed?: int, empty?: int, decide?: int}}
	 */
	public static function page(array $jobRows, int $jobTotal, array $redoRows, int $redoTotal, ?string $bucket, int $offset, int $limit, array $world = []): array
	{
		// The two legacy buckets split the sides; the four tabs each name
		// ONE slice, so a tab never mixes the sides it did not ask for.
		$wantJob = !in_array($bucket, ['redo', 'decide'], true);
		$wantRedo = !in_array($bucket, ['needs_fix', 'damaged', 'failed', 'empty'], true);
		$worldTotal = match ($bucket) {
			'damaged' => (int) ($world['damaged'] ?? 0),
			'failed' => (int) ($world['failed'] ?? 0),
			'empty' => (int) ($world['empty'] ?? 0),
			'decide' => (int) ($world['decide'] ?? 0),
			default => null,
		};

		$rows = [];
		if ($wantJob) {
			$rows = array_merge($rows, $jobRows);
		}
		if ($wantRedo) {
			$rows = array_merge($rows, $redoRows);
		}

		usort($rows, static function (array $a, array $b): int {
			$fa = (int) ($a['finished_at'] ?? 0);
			$fb = (int) ($b['finished_at'] ?? 0);
			$ia = (int) ($a['id'] ?? 0);
			$ib = (int) ($b['id'] ?? 0);
			$oa = (string) ($a['origin'] ?? '');
			$ob = (string) ($b['origin'] ?? '');

			return ($fb <=> $fa) ?: ($ib <=> $ia) ?: strcmp($oa, $ob);
		});

		return [
			'rows' => array_slice($rows, $offset, $limit),
			// A tab's heading is its own world total — the sides' totals can
			// only answer for the buckets they actually count.
			'total' => $worldTotal ?? (($wantJob ? $jobTotal : 0) + ($wantRedo ? $redoTotal : 0)),
			'counts' => array_merge([
				'all' => $jobTotal + $redoTotal,
				'needs_fix' => $jobTotal,
				'redo' => $redoTotal,
			], $world),
		];
	}


	/**
	 * Retry the ids the caller named — the ones that are theirs, and only
	 * those. An id resolves to a job first (needs_fix) and then to a Decide
	 * row (redo); either way the STORED path decides whether the retry runs.
	 *
	 * Refusals are counted and returned, never silently skipped: "0 retried"
	 * with no explanation reads like a broken button, and a refusal the user
	 * cannot see is a refusal they will retry forever.
	 *
	 * @param list<mixed> $ids
	 * @return array{retried: int, refused: int, refused_ids: list<int>, cap: int}
	 */
	public function retry(string $uid, array $ids): array
	{
		$result = ['retried' => 0, 'refused' => 0, 'accepted_ids' => [], 'refused_ids' => [], 'cap' => $this->attention->cap()];
		$prefix = UserScope::prefixFor($uid);
		if ($prefix === '') {
			return $result;
		}

		// One id, one attempt, in a stable order: a request naming the same
		// id five times must not spend five times. An entry may be a bare id
		// (legacy: the namespace is guessed) or a tagged {id, origin} from
		// the listing — the tag routes the id to its own namespace, because
		// job ids and Decide row ids share the same numeric space and the
		// bare-id guess resolves whichever exists first.
		$unique = [];
		foreach ($ids as $raw) {
			if (is_array($raw) && is_numeric($raw['id'] ?? null)) {
				$id = (int) $raw['id'];
				$origin = isset($raw['origin']) && is_string($raw['origin']) && $raw['origin'] !== '' ? $raw['origin'] : null;
				if ($id > 0) {
					$unique[($origin ?? '') . ':' . $id] = [$id, $origin];
				}
				continue;
			}
			if (is_numeric($raw)) {
				$id = (int) $raw;
				if ($id > 0) {
					$unique[':' . $id] = [$id, null];
				}
			}
		}
		ksort($unique);

		// One classified() pass answers every Decide id: a per-id lookup
		// re-scanned the whole ledger once per row (71 ids = 71 full scans).
		$decideIds = [];
		foreach ($unique as [$id, $origin]) {
			if ($origin === 'ledger' || $origin === 'stash') {
				$decideIds[$id] = true;
			}
		}
		$decideOutcomes = $decideIds !== []
			? $this->outcomes->retryRedoRows(array_keys($decideIds), $prefix)
			: [];

		$index = 0;
		foreach ($unique as [$id, $origin]) {
			// The cap is the ONE attention retry cap, counted in attempts:
			// a pasted list cannot spend more than a "retry all" click.
			if ($index >= $result['cap']) {
				$result['refused']++;
				$result['refused_ids'][] = $id;
				$index++;
				continue;
			}
			$index++;
			// A tagged origin routes the id to its own table: the job
			// namespace and the Decide namespace both count from one, so a
			// bare id can name either and the wrong one answering first is
			// the 2026-12-29 refusal (an unretryable photo job shadowed a
			// retryable foreign row).
			if ($origin === 'ledger' || $origin === 'stash') {
				$outcome = $decideOutcomes[$id] ?? Attention::RETRY_MISSING;
			} elseif ($origin === 'job') {
				$outcome = $this->attention->retryOwned($id, $prefix);
			} elseif ($origin === 'file') {
				// A zero-byte disk row names a file that never queued; its id is a
				// file id, and the job-table guess can retry an unrelated job whose
				// numeric id happens to match. Nothing to retry: refuse.
				$outcome = Attention::RETRY_REFUSED;
			} else {
				$outcome = $this->attention->retryOwned($id, $prefix);
				if ($outcome === Attention::RETRY_MISSING) {
					// Not a job id: a Decide row names a file, not a job.
					$outcome = $this->outcomes->retryRedoRow($id, $prefix);
				}
			}
			if ($outcome === Attention::RETRY_DONE) {
				$result['retried']++;
				$result['accepted_ids'][] = $id;
			} else {
				$result['refused']++;
				$result['refused_ids'][] = $id;
			}
		}

		if ($result['refused'] > 0) {
			$this->logger?->info('ocrflow: mine: ' . $result['retried'] . ' retried, ' . $result['refused'] . ' refused for one user');
		}
		return $result;
	}

	/**
	 * Move one of the caller's own files to their trash bin.
	 *
	 * The node is resolved from the CALLER's user folder, and then its stored
	 * path is checked against the caller's `/<uid>/files/` scope before
	 * anything happens to it — file ids are global, so an id alone is not
	 * evidence of ownership. A foreign file is refused with the delete never
	 * attempted (403), a vanished one is 404, and neither is ever a 500.
	 *
	 * `$node->delete()` is the filesystem-layer call, which is what the
	 * files_trashbin hooks intercept. A WebDAV DELETE would bypass them and
	 * destroy the file.
	 */
	public function delete(string $uid, int $fileId): string
	{
		$prefix = UserScope::prefixFor($uid);
		if ($prefix === '' || $this->rootFolder === null) {
			return self::DELETE_REFUSED;
		}

		try {
			$folder = $this->rootFolder->getUserFolder($uid);
			$nodes = $folder->getById($fileId);
		} catch (NotPermittedException) {
			// The account exists but its folder is not readable here. That
			// says nothing about ownership of THIS id, so it is a refusal:
			// nothing was deleted and the answer must not read as success.
			return self::DELETE_REFUSED;
		} catch (NotFoundException) {
			// No user folder at all: there is nothing of theirs to delete,
			// and "gone" is the honest answer for every id they name.
			$this->forgetFile($fileId, $prefix);
			return self::DELETE_MISSING;
		} catch (\Throwable $e) {
			// A missing account lands here on some versions (NoUserException).
			// It is not an ownership answer, so it is not counted as one.
			$this->logger?->warning('ocrflow: mine: cannot open the user folder for a delete: ' . $e->getMessage());
			return self::DELETE_MISSING;
		}

		$node = $nodes[0] ?? null;
		if ($node === null) {
			// A user folder resolves only the ids inside that user's own
			// space (Root::getById does the same: it searches the mounts of
			// the CURRENT user), so an empty answer means "not here" — which
			// is either "gone" or "not yours", and the panel must say which.
			//
			// The mount cache is the one public API that knows which user's
			// mount holds an id, so it turns the empty answer into the right
			// one. This IS an existence oracle for file ids, deliberately:
			// "403, not yours" is the honest answer, ids are global and
			// guessable anyway, and the oracle never reveals anything the
			// caller could act on.
			return $this->heldByAnotherUser($uid, $fileId)
				? self::DELETE_REFUSED
				: $this->forgetAndMissing($fileId, $prefix);
		}

		// The one ownership rule, the same one the listing applies. A
		// resolved node that is not under the caller's scope is refused
		// BEFORE the delete: `never()`, not "deleted nothing".
		if (!UserScope::owns($node->getPath(), $prefix)) {
			$this->logger?->warning('ocrflow: mine: refused a delete of a node outside the caller\'s scope');
			return self::DELETE_REFUSED;
		}

		try {
			$node->delete();
		} catch (NotPermittedException) {
			// A lock or a read-only mount: the file is still there, so this
			// is a refusal and the caller must not be told it is gone.
			return self::DELETE_REFUSED;
		} catch (NotFoundException) {
			// Vanished between the lookup and the unlink, so the trash never
			// saw it; the honest answer is the same 404 a second click gets.
			return self::DELETE_MISSING;
		} catch (\Throwable $e) {
			$this->logger?->error('ocrflow: mine: delete failed for file ' . $fileId . ': ' . $e->getMessage());
			return self::DELETE_FAILED;
		}

		$this->forgetFile($fileId, $prefix);
		return self::DELETE_DONE;
	}

	private function forgetAndMissing(int $fileId, string $prefix): string
	{
		$this->forgetFile($fileId, $prefix);
		return self::DELETE_MISSING;
	}

	/**
	 * Remove the caller's job rows for a file that is gone from their files
	 * (trashed or deleted). The ledger row stays: it is the file's settled
	 * verdict, and a file restored from trash must not be OCR'd and billed
	 * again. The path predicate keeps a mount-cache miss from touching rows
	 * that are not inside the caller's own scope.
	 */
	private function forgetFile(int $fileId, string $prefix): void
	{
		$this->jobs?->deleteQueuedForFile($fileId, $prefix);
		$this->jobs?->deleteTerminalForFile($fileId, $prefix);
	}

	/**
	 * Does any user OTHER than $uid have a mount holding this file id?
	 *
	 * "Nobody has it" and "somebody else has it" are the two answers a user
	 * folder cannot give, and they are exactly the two a Delete must
	 * distinguish (404 vs 403).
	 */
	private function heldByAnotherUser(string $uid, int $fileId): bool
	{
		if ($this->mountCache === null) {
			return false;
		}
		try {
			$mounts = $this->mountCache->getMountsForFileId($fileId);
		} catch (\Throwable $e) {
			// A cache that cannot answer is not an ownership finding: the
			// safe reading is "not yours", which is 404 and deletes nothing.
			$this->logger?->warning('ocrflow: mine: cannot ask the mount cache about a file id: ' . $e->getMessage());
			return false;
		}
		foreach ($mounts as $mount) {
			$owner = $mount->getUser();
			if ($owner === null || $owner->getUID() === $uid) {
				// The caller's own mount, or an entry with no user: this is
				// "gone for this request", not someone else's file.
				continue;
			}
			return true;
		}
		return false;
	}

	/**
	 * Delete a selection: one request, one answer that says what happened to
	 * every id. Bounded by the same `attention_retry_cap` a retry-all obeys,
	 * counted in attempts, so a pasted list cannot delete more files than a
	 * deliberate batch would.
	 *
	 * Refusals are counted and named, never silently skipped — "deleted 2"
	 * for a list of three reads as though the third one went too.
	 *
	 * @param list<mixed> $ids
	 * @return array{deleted: int, refused: int, refused_ids: list<int>, cap: int}
	 */
	public function deleteMany(string $uid, array $ids): array
	{
		$result = ['deleted' => 0, 'refused' => 0, 'refused_ids' => [], 'cap' => $this->attention->cap()];
		if (UserScope::prefixFor($uid) === '') {
			return $result;
		}

		// One id, one attempt: a request naming the same id five times must
		// not spend the cap five times.
		$unique = [];
		foreach ($ids as $raw) {
			if (is_numeric($raw)) {
				$unique[(int) $raw] = true;
			}
		}
		$wanted = array_keys($unique);
		sort($wanted);

		foreach ($wanted as $index => $id) {
			if ($index >= $result['cap']) {
				$result['refused']++;
				$result['refused_ids'][] = $id;
				continue;
			}
			if ($this->delete($uid, $id) === self::DELETE_DONE) {
				$result['deleted']++;
			} else {
				$result['refused']++;
				$result['refused_ids'][] = $id;
			}
		}

		// One log line per batch, the way the retry door does it: the ids
		// themselves are the user's file names, and a log is not the place
		// for them.
		if ($result['deleted'] > 0 || $result['refused'] > 0) {
			$this->logger?->info('ocrflow: mine: ' . $result['deleted'] . ' deleted, ' . $result['refused'] . ' refused for one user');
		}

		return $result;
	}

	/**
	 * Resolve a filter to the id set server-side, scoped to the caller:
	 * the client never supplies ids for a filter action.
	 *
	 * @return list<int>
	 */
	public function idsForFilter(string $uid, ?string $reason, ?string $foreignSource): array
	{
		$ids = [];
		$seen = [];
		$offset = 0;
		while (true) {
			$result = $this->list($uid, static::MAX_ROWS, $offset, null, null, $reason, $foreignSource);
			foreach ($result['rows'] as $row) {
				$id = (int) ($row['id'] ?? 0);
				$origin = is_string($row['origin'] ?? null) ? $row['origin'] : '';
				if ($id <= 0 || isset($seen[$origin . ':' . $id])) {
					continue;
				}
				$seen[$origin . ':' . $id] = true;
				$ids[] = ['id' => $id, 'origin' => $origin];
			}
			$offset += static::MAX_ROWS;
			if (count($result['rows']) < static::MAX_ROWS || $offset >= (int) $result['total'] + static::MAX_ROWS) {
				// Page drained (or the pager cannot trust its own total across
				// merged sides): stop rather than loop on a full page forever.
				break;
			}
		}
		return $ids;
	}

	/**
	 * Retry every row matching the filter, re-resolving ids here and
	 * re-checking retryability per id. Returns per-id accepted/refused, not
	 * a bare total.
	 *
	 * @return array{retried: int, refused: int, accepted_ids: list<int>, refused_ids: list<int>, cap: int}
	 */
	public function retryFiltered(string $uid, ?string $reason, ?string $foreignSource): array
	{
		return $this->retry($uid, $this->idsForFilter($uid, $reason, $foreignSource));
	}

	/**
	 * Facets over the canonicalized base rows: one reason tab per canonical
	 * code (legacy aliases merge), and one foreign producer entry per
	 * normalized key with its raw label and count.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return array{reason: array<string, int>, foreign: array<string, array{label: string, count: int}>}
	 */
	public static function facetsOf(array $rows): array
	{
		$reason = [];
		$foreign = [];
		$policy = new RetryPolicy();
		foreach ($rows as $row) {
			$rawCode = isset($row['code']) && is_string($row['code']) && $row['code'] !== '' ? $row['code'] : null;
			if ($rawCode !== null) {
				$code = $policy->canonical($rawCode);
				$reason[$code] = ($reason[$code] ?? 0) + 1;
			}
			$rawForeign = isset($row['foreign_source']) && is_string($row['foreign_source']) ? $row['foreign_source'] : null;
			$key = Ledger::foreignKey($rawForeign);
			if (!isset($foreign[$key])) {
				$foreign[$key] = ['label' => Ledger::foreignLabel($rawForeign), 'count' => 0];
			}
			$foreign[$key]['count']++;
			// The first raw label wins so the facet shows the producer once,
			// not a mixture of whitespace variants.
		}
		arsort($reason);
		return ['reason' => $reason, 'foreign' => $foreign];
	}

	/**
	 * Filter rows by canonical reason code and/or normalized foreign key;
	 * the filter is compared against canonicalized row values so an alias
	 * filter finds the canonical row and vice versa.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	public static function filterRows(array $rows, ?string $reason, ?string $foreignSource): array
	{
		$policy = new RetryPolicy();
		$wantReason = ($reason !== null && $reason !== '') ? $policy->canonical($reason) : null;
		$wantForeign = ($foreignSource !== null && $foreignSource !== '') ? Ledger::foreignKey($foreignSource) : null;
		if ($wantReason === null && $wantForeign === null) {
			return $rows;
		}
		return array_values(array_filter($rows, static function (array $row) use ($policy, $wantReason, $wantForeign): bool {
			if ($wantReason !== null) {
				$rowCode = isset($row['code']) && is_string($row['code']) && $row['code'] !== '' ? $row['code'] : null;
				if ($rowCode === null || $policy->canonical($rowCode) !== $wantReason) {
					return false;
				}
			}
			if ($wantForeign !== null) {
				$rowForeign = isset($row['foreign_source']) && is_string($row['foreign_source']) ? $row['foreign_source'] : null;
				if (Ledger::foreignKey($rowForeign) !== $wantForeign) {
					return false;
				}
			}
			return true;
		}));
	}

	/**
	 * One row, cut down to what the personal panel shows: the path, the fix
	 * hint, which queue it is on, how many attempts it has had and how old
	 * it is. `age` is seconds since the row was decided; null when the row
	 * does not know, so the panel can omit it instead of inventing a zero.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function row(array $row, string $origin, bool $retryable): array
	{
		return \OCA\OcrFlow\Report\FileRow::of($row, $origin, $retryable);
	}
}
