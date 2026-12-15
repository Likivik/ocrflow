<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Controller;

use OCA\OcrFlow\AppInfo\Application;
use OCA\OcrFlow\BackgroundJob\ScanJob;
use OCA\OcrFlow\Service\SpendPolicy;
use OCA\OcrFlow\Storage\SpendJournal;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Report\CategoryRow;
use OCA\OcrFlow\Report\PanelReport;
use OCA\OcrFlow\Report\ProvenanceRows;
use OCA\OcrFlow\Service\AccessGate;
use OCA\OcrFlow\Service\EnginePolicy;
use OCA\OcrFlow\Service\OutcomeCatalog;
use OCA\OcrFlow\Service\RetryPolicy;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCSController;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * The user plane: what the Files sidebar and the admin settings talk to.
 *
 * Every method runs as the logged-in user, so Nextcloud's own filesystem
 * permissions decide what can be scanned — the app never enumerates another
 * user's tree.
 */
class StatusController extends OCSController
{
	/** Files one click takes when the panel says nothing. */
	private const DEFAULT_PROCESS_LIMIT = 25;
	public function __construct(
		string $appName,
		IRequest $request,
		private JobStore $jobStore,
		private EnqueueService $enqueue,
		private IJobList $jobs,
		private IUserSession $userSession,
		private AccessGate $access,
		private EnginePolicy $engine,
		private PanelReport $panelReport,
		// Money is booked per run at claim (SpendJournal); the request path
		// only queues and reports. The old click-counter is gone.
		private SpendJournal $spend,
		private SpendPolicy $spendPolicy,
		private ?RetryPolicy $retryPolicy = null,
		private ?IConfig $config = null,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		// One report per request, from aggregates. It used to be computed twice
		// per load — once here and once inside blocks() — each time over every
		// file id the user owns.
		$report = $this->panelReport->forUser($this->uid());
		$blocks = $this->blocks($report);

		// The cards ask for their own slice of every grouping: the Processed
		// card must not show error rows, the attention card must not show
		// successes. An unknown scope falls back to the full view.
		$scope = (string) ($this->request->getParam('scope') ?? 'all');
		if (!in_array($scope, ['all', 'processed', 'attention'], true)) {
			$scope = 'all';
		}

		return new DataResponse([
			'queue' => $this->jobStore->counts(),
			// "Skipped" is six decisions, not one: a photo, a born-digital
			// PDF, our own stamp, a foreign tesseract layer, an unsupported
			// type. Split by the code the worker already records, with the
			// sentence the app already writes for that code.
			// What happened to the files, per file: six blocks, each with the
			// rows that add up to its total. This is the report; `queue` stays
			// for the filter chips only.
			'blocks' => $blocks,
			// The three numbers the simple view shows. The server owns
			// "processed": the client must never add counts locally and drift.
			'summary' => $this->summary($report, $blocks),
			'views' => $this->views($report, $scope),
			// The button's own numbers, next to the counts they belong to:
			// how many it takes, what is left of the day, and what the last
			// month says a file costs.
			'process' => [
				'batch_size' => $this->batchSizePreference(),
				'max_files' => $this->spendPolicy->perClickCap(),
				'daily_units' => $this->spend->todayUnits($this->uid()),
				'daily_cap_pages' => $this->spendPolicy->capPages(),
				'estimate' => $this->panelReport->pageStatsFor($this->uid()),
			],
			// Whether the instance will do OCR at all. The sidebar can say
			// "not configured" instead of offering a button that queues nothing.
			'engine' => $this->engine->current(),
			'engine_configured' => $this->engine->isConfigured(),
		]);
	}

	/**
	 * Five groupings of the same library. Each one is a partition: the top
	 * rows add up to the total, so a person can switch the grouping without
	 * the number they were looking at changing meaning.
	 *
	 * A scope narrows every grouping to one card's slice of the library:
	 * `processed` keeps the five successful states, `attention` keeps the
	 * problems and the waiting files, `all` keeps everything. The two scoped
	 * views together still partition the same total — that is what makes it
	 * safe for two cards to show two different slices of one library.
	 *
	 * @param array<string, mixed> $report
	 * @return array<string, list<array<string, mixed>>>
	 */
	private function views(array $report, string $scope = 'all'): array
	{
		$byCode = is_array($report['by_code'] ?? null) ? $report['by_code'] : [];
		$queue = (int) ($report['queue']['queued'] ?? 0) + (int) ($report['queue']['claimed'] ?? 0);
		$never = (int) ($report['never_processed'] ?? 0);
		$waiting = $never + $queue;

		$policy = new RetryPolicy();
		$inScope = static function (string $block) use ($scope): bool {
			return match ($scope) {
				'processed' => in_array($block, ['read', 'no_text', 'produced', 'born_digital', 'image'], true),
				'attention' => in_array($block, ['not_processed', 'queue', 'error'], true),
				default => true,
			};
		};

		$blockCount = static function (string $block) use ($byCode): int {
			$policy = new RetryPolicy();
			$sum = 0;
			foreach ($byCode as $code => $count) {
				if ($policy->blockOf((string) $code) === $block) {
					$sum += (int) $count;
				}
			}
			return $sum;
		};

		$row = static fn (string $id, string $label, int $count, array $children = []): array => [
			'id' => $id,
			'label' => $label,
			'count' => $count,
			'children' => $children,
		];

		$outcomeBlocks = [
			'not_processed' => 'not_processed',
			'queue' => 'queue',
			'error' => 'error',
			'read' => 'read',
			'no_text' => 'no_text',
			'produced' => 'produced',
			'born_digital' => 'born_digital',
			'image' => 'image',
		];
		$outcome = [];
		foreach ($outcomeBlocks as $id => $block) {
			if (!$inScope($block)) {
				continue;
			}
			$count = in_array($block, ['not_processed', 'queue'], true)
				? ($block === 'not_processed' ? $never : $queue)
				: $blockCount($block);
			$outcome[] = $row($id, RetryPolicy::BLOCKS[$id], $count);
		}

		// A facet row survives only if at least one of its members belongs
		// to the requested scope; an empty row would read as "zero files",
		// which is a different claim than "these files are on the other card".
		$how = [];
		if ($inScope('read') || $inScope('produced')) {
			$how[] = $row('ocr', 'OCRed by OcrFlow',
				($inScope('read') ? $blockCount('read') : 0) + ($inScope('produced') ? $blockCount('produced') : 0));
		}
		if ($inScope('born_digital')) {
			$how[] = $row('native', 'Already had text', $blockCount('born_digital'));
		}
		if ($inScope('no_text') || $inScope('error') || $inScope('image') || $inScope('not_processed')) {
			$how[] = $row('none', 'No OCR text',
				($inScope('no_text') ? $blockCount('no_text') : 0)
				+ ($inScope('image') ? $blockCount('image') : 0)
				+ ($inScope('error') ? $blockCount('error') : 0)
				+ ($inScope('not_processed') ? $waiting : 0));
		}

		// The source is the file the person put in Nextcloud. A PDF we wrote
		// from an image is a result, not a source: counting it as PDF would
		// invent a scan that never existed. A no-text file cannot be split
		// back into PDF and image from the ledger's code alone, so it gets
		// its own row rather than being counted as the wrong source.
		$source = [];
		if ($inScope('read') || $inScope('born_digital')) {
			$source[] = $row('pdf', 'PDF',
				($inScope('read') ? $blockCount('read') : 0) + ($inScope('born_digital') ? $blockCount('born_digital') : 0));
		}
		if ($inScope('image') || $inScope('produced')) {
			$source[] = $row('image', 'Image',
				($inScope('image') ? $blockCount('image') : 0) + ($inScope('produced') ? $blockCount('produced') : 0));
		}
		if ($inScope('no_text')) {
			$source[] = $row('no_text', 'No text found', $blockCount('no_text'));
		}
		if ($inScope('error')) {
			$source[] = $row('unknown', 'Unknown', $blockCount('error'));
		}
		if ($inScope('not_processed')) {
			$source[] = $row('not_processed', RetryPolicy::BLOCKS['not_processed'], $waiting);
		}

		$folders = [];
		foreach (is_array($report['by_folder'] ?? null) ? $report['by_folder'] : [] as $entry) {
			$folder = (string) ($entry['folder'] ?? '(root)');
			$code = $entry['code'] ?? null;
			$block = $policy->blockOf($code === null ? null : (string) $code);
			if (!$inScope($block)) {
				continue;
			}
			$folders[$folder] ??= ['count' => 0, 'children' => []];
			$folders[$folder]['children'][] = $row(
				(string) ($code ?? 'read'),
				RetryPolicy::BLOCKS[$block] ?? (string) $code,
				(int) ($entry['count'] ?? 0),
			);
			$folders[$folder]['count'] += (int) ($entry['count'] ?? 0);
		}
		$folderRows = [];
		foreach ($folders as $folder => $data) {
			$folderRows[] = $row($folder, $folder, $data['count'], $data['children']);
		}
		if ($inScope('not_processed')) {
			$folderRows[] = $row('not_processed', RetryPolicy::BLOCKS['not_processed'], $waiting);
		}

		$readers = [];
		foreach (is_array($report['by_engine'] ?? null) ? $report['by_engine'] : [] as $entry) {
			$engine = $entry['engine'] ?? null;
			$code = $entry['code'] ?? null;
			$block = $policy->blockOf($code === null ? null : (string) $code);
			if (!$inScope($block)) {
				continue;
			}
			$reader = OutcomeCatalog::readerName(
				$engine === null ? null : (string) $engine,
				isset($entry['engine_model']) && $entry['engine_model'] !== '' ? (string) $entry['engine_model'] : null,
			);
			$readers[$reader] ??= ['count' => 0, 'children' => []];
			$readers[$reader]['children'][] = $row(
				(string) ($code ?? 'read'),
				RetryPolicy::BLOCKS[$block] ?? (string) $code,
				(int) ($entry['count'] ?? 0),
			);
			$readers[$reader]['count'] += (int) ($entry['count'] ?? 0);
		}
		$engineRows = [];
		foreach ($readers as $reader => $data) {
			$engineRows[] = $row($reader, $reader, $data['count'], $data['children']);
		}
		if ($inScope('not_processed')) {
			$engineRows[] = $row(
				'waiting',
				RetryPolicy::BLOCKS['not_processed'],
				$waiting,
				[$row('not_processed', RetryPolicy::BLOCKS['not_processed'], $waiting)],
			);
		}

		return [
			'outcome' => self::descending($outcome),
			'how' => self::descending($how),
			'source' => self::descending($source),
			'folder' => self::descending($folderRows),
			'engine' => self::descending($engineRows),
		];
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private static function descending(array $rows): array
	{
		usort($rows, static fn (array $a, array $b): int => ((int) $b['count']) <=> ((int) $a['count']));
		return $rows;
	}

	/**
	 * The whole library in three numbers that add up to the total.
	 *
	 * @param array<string, mixed> $report
	 * @param list<array<string, mixed>> $blocks
	 * @return array{attention:int, not_processed:int, processed:int}
	 */
	private function summary(array $report, array $blocks): array
	{
		$notProcessed = (int) ($report['never_processed'] ?? 0)
			+ (int) ($report['queue']['queued'] ?? 0)
			+ (int) ($report['queue']['claimed'] ?? 0);

		$attention = 0;
		foreach ($blocks as $block) {
			if (($block['id'] ?? '') === 'error') {
				$attention = (int) ($block['count'] ?? 0);
			}
		}

		return [
			'attention' => $attention,
			'not_processed' => $notProcessed,
			'processed' => max(0, (int) ($report['total'] ?? 0) - $attention - $notProcessed),
		];
	}

	/**
	 * Eight blocks, each with the rows that add up to it.
	 *
	 * The block comes from the outcome code (`RetryPolicy::blockOf`), never from
	 * the row's `status`: 7 live rows carry `status='skipped'` while their
	 * verdict is "needs a person", and grouping by status put them in the wrong
	 * block for as long as anyone looked at it.
	 *
	 * @return list<array{id: string, label: string, count: int, rows: list<array<string, mixed>>}>
	 */
	private function blocks(array $report): array
	{
		$policy = $this->retryPolicy ?? new RetryPolicy();

		// Files, by the block their latest outcome belongs to.
		$byBlock = [];
		foreach ($report['by_code'] as $code => $count) {
			$byBlock[$policy->blockOf((string) $code)] = ($byBlock[$policy->blockOf((string) $code)] ?? 0) + $count;
		}

		$blocks = [];
		foreach (RetryPolicy::BLOCKS as $id => $label) {
			$rows = [];
			$count = $byBlock[$id] ?? 0;

			if ($id === 'read') {
				$meetsBar = fn (string $engine, string $version): bool => $this->engine->meetsBar($engine, $version);
				$rows = ProvenanceRows::collapse($report['read_by_engine'], '', 'read|', $meetsBar);
			}

			if ($id === 'no_text') {
				// No text is its own outcome: the reader looked and found
				// nothing. The block label says that once; the rows name the
				// reader, not the outcome, so they do not repeat it.
				$meetsBar = fn (string $engine, string $version): bool => $this->engine->meetsBar($engine, $version);
				$rows = ProvenanceRows::collapse($report['no_text_by_engine'] ?? [], '', 'no_text|', $meetsBar);
				$count = 0;
				foreach ($rows as $row) {
					$count += (int) $row['count'];
				}
			}

			if ($id === 'produced') {
				// We wrote it; no engine bar applies. The facts are inherited
				// from the source, and the writer's runtime version is not a
				// reason to hide the file from the person counting it.
				$rows = ProvenanceRows::collapse($report['produced_by_engine'] ?? [], '', 'produced|', static fn (): bool => true);
				$count = 0;
				foreach ($rows as $row) {
					$count += (int) $row['count'];
				}
			}

			if ($id === 'queue') {
				$rows[] = \OCA\OcrFlow\Report\CategoryRow::of('queued', 'Waiting to be processed', $report['queue']['queued']);
				$rows[] = \OCA\OcrFlow\Report\CategoryRow::of('claimed', 'Being processed right now', $report['queue']['claimed']);
				$count = $report['queue']['queued'] + $report['queue']['claimed'];
			}

			if ($id === 'error') {
				foreach ($report['by_code'] as $code => $n) {
					if ($policy->blockOf((string) $code) !== 'error') {
						continue;
					}
					$entry = $policy->entry((string) $code);
					// A label, not the sentence: the rows sit in a column of counts,
					// and the sentence explains the code. It rides along as `title`
					// so a pointer can still ask.
					$rows[] = \OCA\OcrFlow\Report\CategoryRow::of(
						(string) $code,
						$entry['short'] ?? (string) $code,
						$n,
						$entry['text'] ?? '',
					);
				}
				$count = 0;
				foreach ($rows as $row) {
					$count += (int) $row['count'];
				}
			}

			$blocks[] = [
				'id' => $id,
				'label' => $label,
				// "Not processed yet" is a fact about the disk, not about a code.
				'count' => $id === 'not_processed' ? $report['never_processed'] : $count,
				'rows' => $rows,
			];
		}
		return $blocks;
	}

	/**
	 * The current user's id. The report is per user: their tree, their files.
	 */
	private function uid(): string
	{
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	#[NoAdminRequired]
	public function job(int $id): DataResponse
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException('no session');
		}
		$job = $this->jobStore->getById($id);
		// "Does not exist" and "not yours" must be the same answer: a guessed
		// id must not tell an attacker which is which.
		if ($job === null || !$this->ownsPath($user, $job->getPath())) {
			return new DataResponse(['message' => 'no such job'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($job->toApi());
	}

	/**
	 * Queue a whole folder. Returns immediately with the background job's name:
	 * a folder scan of a real archive is thousands of nodes and cannot live in an
	 * HTTP request.
	 *
	 * @throws OCSForbiddenException
	 */
	#[NoAdminRequired]
	public function scan(): DataResponse
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException('no session');
		}
		// Group list + per-user opt-out. Empty group list means everyone, so
		// this is a no-op for an instance that never configured it.
		if (!$this->access->canProcess($user)) {
			throw new OCSForbiddenException('OCR is not enabled for your account');
		}

		// Not configured is not forbidden: 409 says "ask your administrator",
		// which is true, and keeps the distinction visible to the client.
		if (!$this->engine->isConfigured()) {
			return new DataResponse([
				'message' => 'No OCR engine is configured',
				'engine' => EnginePolicy::NONE,
			], Http::STATUS_CONFLICT);
		}

		$path = (string) $this->request->getParam('path', '/');
		$this->jobs->add(ScanJob::class, ['user' => $user->getUID(), 'path' => $path]);

		return new DataResponse(['queued' => true, 'path' => $path]);
	}



	/**
	 * How many files the panel's field shows. A preference only; the run clamps
	 * it again against the admin's ceiling.
	 */
	private function batchSizePreference(): int
	{
		if ($this->config === null) {
			return self::DEFAULT_PROCESS_LIMIT;
		}
		$raw = trim((string) $this->config->getUserValue($this->uid(), Application::APP_ID, 'process_batch_size', (string) self::DEFAULT_PROCESS_LIMIT));
		return ctype_digit($raw) && (int) $raw > 0 ? min((int) $raw, $this->spendPolicy->perClickCap()) : self::DEFAULT_PROCESS_LIMIT;
	}

	/**
	 * Queue this user's own unprocessed files — the button under
	 * "Not processed yet".
	 *
	 * The number is tunable in the panel and clamped here as well: a client is
	 * not trusted to respect its own field, and the daily counter is the only
	 * thing standing between a trial budget and a stuck finger.
	 */
	#[NoAdminRequired]
	public function process(): DataResponse
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException('no session');
		}
		if (!$this->request->passesCSRFCheck()) {
			return new DataResponse(['message' => 'CSRF check failed'], Http::STATUS_PRECONDITION_FAILED);
		}
		if (!$this->access->canProcess($user)) {
			throw new OCSForbiddenException('OCR is not enabled for your account');
		}
		if (!$this->engine->isConfigured()) {
			return new DataResponse([
				'message' => 'No OCR engine is configured',
				'engine' => EnginePolicy::NONE,
			], Http::STATUS_CONFLICT);
		}

		// Queuing is free: a click queues. The money is booked per run when
		// the worker CLAIMS it (see SpendJournal), so the daily cap lives
		// where the engine runs, not here. One honest number in the answer:
		// what the journal says this user has spent today, in pages.
		$cap = $this->spendPolicy->perClickCap();
		$raw = $this->request->getParam('limit');
		$limit = $raw === null ? min(self::DEFAULT_PROCESS_LIMIT, $cap) : (int) $raw;
		$limit = max(1, min($limit, $cap));

		$uid = $user->getUID();
		$result = $this->enqueue->enqueueNeverProcessed($uid, $limit, $this->engine->engineForJob());

		return new DataResponse([
			'queued' => $result['queued'],
			'refused' => $result['refused'],
			'skipped_young' => $result['young'],
			'remaining' => $result['remaining'],
			'limit' => $limit,
			'daily_units' => $this->spend->todayUnits($uid),
			'daily_cap_pages' => $this->spendPolicy->capPages(),
		]);
	}

	/**
	 * Remember how many files the button should take. A preference, not a
	 * permission: the clamp is applied again on every run.
	 */
	#[NoAdminRequired]
	public function batchSize(): DataResponse
	{
		if ($this->userSession->getUser() === null) {
			throw new OCSForbiddenException('no session');
		}
		if (!$this->request->passesCSRFCheck()) {
			return new DataResponse(['message' => 'CSRF check failed'], Http::STATUS_PRECONDITION_FAILED);
		}

		$size = max(1, min((int) ($this->request->getParam('size') ?? self::DEFAULT_PROCESS_LIMIT), $this->spendPolicy->perClickCap()));
		$this->config?->setUserValue($this->uid(), Application::APP_ID, 'process_batch_size', (string) $size);

		return new DataResponse(['size' => $size]);
	}

	/**
	 * Whether this path belongs to this user.
	 *
	 * Every queued path is `<uid>/files/<rel>` — the shape
	 * QueueController::splitPath() defines. Job metadata (its path, its error
	 * text, its page count) belongs to the file's owner.
	 */
	private function ownsPath(IUser $user, string $path): bool
	{
		$parts = QueueController::splitPath($path);
		return $parts !== null && $parts[0] === $user->getUID();
	}

	/**
	 * Per-file answer for the sidebar. `status` is this app's opinion of the
	 * file, not the file's own metadata — the sidebar must not have to download
	 * a 40 MB scan to render a label.
	 */
	#[NoAdminRequired]
	public function file(): DataResponse
	{
		$path = (string) $this->request->getParam('path', '');
		if ($path === '') {
			return new DataResponse(['message' => 'path is required'], Http::STATUS_BAD_REQUEST);
		}
		$user = $this->userSession->getUser();
		// Not yours → the same answer as "never queued": probing foreign paths
		// must learn nothing about other users' documents.
		if ($user === null || !$this->ownsPath($user, $path)) {
			return new DataResponse(['path' => $path, 'status' => 'unknown']);
		}
		$job = $this->jobStore->findByPath($path);
		if ($job === null) {
			return new DataResponse(['path' => $path, 'status' => 'unknown']);
		}
		return new DataResponse([
			'path' => $path,
			'status' => $job->getStatus(),
			'reason' => $job->getReason(),
			'engine' => $job->getEngine(),
			'pages' => $job->getPages(),
			'chars' => $job->getChars(),
		]);
	}

}
