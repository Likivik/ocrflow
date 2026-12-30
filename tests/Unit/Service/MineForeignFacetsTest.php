<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Service;

use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Service\Mine;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * [unit] Panel list filters/facets and filter-based bulk retry.
 */
class MineForeignFacetsTest extends TestCase
{
	private function attentionWith(?JobStore $jobs = null): StoreAttention
	{
		return new StoreAttention(
			$jobs ?? $this->createMock(JobStore::class),
			$this->createMock(Ledger::class),
			$this->createMock(EnqueueService::class),
		);
	}

	private function outcomesWithAttention(): StoreOutcomes
	{
		// StoreOutcomes' own attention reader must also use mocked seams,
		// or a retried Decide row reaches a Ledger with no constructor.
		return new StoreOutcomes([], [], $this->attentionWith());
	}

	/**
	 * @return array<string, mixed>
	 */
	private function foreignRow(int $id, ?string $foreign, string $reason = 'skip_ocred_by_suspected_foreign', int $at = 1000): array
	{
		return [
			'id' => $id, 'file_id' => $id, 'path' => '/alice/files/' . $id . '.pdf',
			'status' => 'skipped', 'reason' => $reason,
			'engine' => null, 'engine_version' => null, 'etag' => 'e' . $id,
			'updated_at' => $at, 'foreign_source' => $foreign,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function jobRow(int $id, string $code, int $at = 1000): array
	{
		return [
			'id' => $id, 'path' => '/alice/files/job-' . $id . '.pdf',
			'reason_code' => $code, 'reason' => $code,
			'error' => null, 'attempts' => 1, 'finished_at' => $at,
		];
	}

	public function testForeignFacetsGroupByNormalizedKeyWithRawLabelAndUnknown(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
			$this->foreignRow(2, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1009),
			$this->foreignRow(3, null, 'skip_ocred_by_suspected_foreign', 1008),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 50);
		$facets = $result['facets'];

		$this->assertSame(2, $facets['foreign']['genius-scan']['count']);
		$this->assertSame('Genius Scan', $facets['foreign']['genius-scan']['label']);
		$this->assertSame(1, $facets['foreign']['unknown']['count']);
		$this->assertSame('unknown', $facets['foreign']['unknown']['label']);
	}

	public function testLegacyReasonAliasesMergeIntoSingleCanonicalFacet(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
			$this->foreignRow(2, 'Other', 'source_changed', 1009),
			$this->foreignRow(3, 'Other', 'skip_source_changed_result_saved', 1008),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 50);
		$reason = $result['facets']['reason'];

		$this->assertSame(1, $reason['skip_ocred_by_suspected_foreign']);
		$this->assertSame(2, $reason['skip_source_changed_result_saved'], 'alias and canonical must be one facet, never two');
		$this->assertArrayNotHasKey('source_changed', $reason);
	}

	public function testReasonFilterCanonicalizesTheRequestAndMatchesLegacyRows(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
			$this->foreignRow(2, 'Other', 'source_changed', 1009),
			$this->foreignRow(3, 'Genius Scan', 'skip_source_changed_result_saved', 1008),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 50, 0, null, null, 'skip_source_changed_result_saved');
		$ids = array_column($result['rows'], 'id');
		sort($ids);

		$this->assertSame([2, 3], $ids);
		$this->assertSame(2, $result['total']);
	}

	public function testForeignSourceFilterMatchesNormalizedKeyAndKeepsRowsInSync(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
			$this->foreignRow(2, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1009),
			$this->foreignRow(3, 'Adobe Scan', 'skip_ocred_by_suspected_foreign', 1008),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 50, 0, null, null, null, 'Genius Scan');
		$ids = array_column($result['rows'], 'id');
		sort($ids);

		$this->assertSame([1, 2], $ids);
		$this->assertSame(2, $result['total']);
		$this->assertSame(2, $result['facets']['foreign']['genius-scan']['count']);
	}

	public function testFilterBulkRetryOnlyTouchesRowsInsideTheFilterSet(): void
	{
		$geniusJob = new Job();
		$geniusJob->setId(100);
		$geniusJob->setPath('/alice/files/genius.pdf');
		$geniusJob->setReasonCode('skip_ocred_by_suspected_foreign');
		$geniusJob->setFileId(100);

		$retryable = new Job();
		$retryable->setId(5);
		$retryable->setPath('/alice/files/timeout.pdf');
		$retryable->setReasonCode('error_provider_timed_out');
		$retryable->setFileId(5);

		$lookedUp = [];
		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturnCallback(static function (int $id) use ($retryable, &$lookedUp): ?Job {
			$lookedUp[] = $id;
			return $id === 5 ? $retryable : null;
		});

		$attention = $this->attentionWith($jobs);
		$attention->rows = [
			$this->jobRow(5, 'error_provider_timed_out', 1020),
		];
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(100, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
		];
		$mine = new Mine($attention, $outcomes);

		$result = $mine->retryFiltered('alice', 'error_provider_timed_out', null);

		$this->assertSame([5], $result['accepted_ids']);
		$this->assertSame([], $result['refused_ids']);
		$this->assertSame(1, $result['retried']);
		$this->assertNotContains(100, $lookedUp, 'a row outside the filter set must never be looked up, let alone mutated');
	}

	public function testFilteredBulkRetryReturnsPerIdAcceptedAndRefused(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(100, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
		];
		$attention = $this->attentionWith();
		// No job rows exist for these ids, so the job path refuses them.
		$mine = new Mine($attention, $outcomes);

		$result = $mine->retryFiltered('alice', 'skip_ocred_by_suspected_foreign', 'Genius Scan');

		$this->assertArrayHasKey('accepted_ids', $result);
		$this->assertArrayHasKey('refused_ids', $result);
		$this->assertSame([100], $result['accepted_ids'], 'a retryable Decide row is accepted per id');
		$this->assertSame([], $result['refused_ids']);
	}

	public function testFilterBulkRetryIsNotConfusedByAJobIdCollision(): void
	{
		// Live regression (2026-12-29): a Decide row with id 7827 was refused
		// because an UNRELATED job 7827 (a photo skip, unretryable) answered
		// the job-namespace lookup first. Ids from the listing must resolve
		// in their own namespace, not the first numeric match.
		$photoJob = new Job();
		$photoJob->setId(100);
		$photoJob->setPath('/alice/files/photo.pdf');
		$photoJob->setReasonCode('skip_classifier_says_photo');
		$photoJob->setFileId(100);

		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturnCallback(
			static fn (int $id): ?Job => $id === 100 ? $photoJob : null,
		);

		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(100, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
		];
		$mine = new Mine($this->attentionWith($jobs), $outcomes);

		$result = $mine->retryFiltered('alice', 'skip_ocred_by_suspected_foreign', 'Genius Scan');

		$this->assertSame([100], $result['accepted_ids'], 'the Decide row 100 is retried as itself');
		$this->assertSame([], $result['refused_ids'], 'the unrelated photo job must not answer for it');
	}

	public function testTaggedLedgerIdSkipsTheJobNamespace(): void
	{
		$photoJob = new Job();
		$photoJob->setId(100);
		$photoJob->setPath('/alice/files/photo.pdf');
		$photoJob->setReasonCode('skip_classifier_says_photo');
		$photoJob->setFileId(100);

		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturnCallback(
			static fn (int $id): ?Job => $id === 100 ? $photoJob : null,
		);

		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(100, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
		];
		$mine = new Mine($this->attentionWith($jobs), $outcomes);

		$result = $mine->retry('alice', [['id' => 100, 'origin' => 'ledger']]);

		$this->assertSame([100], $result['accepted_ids']);
		$this->assertSame([], $result['refused_ids']);
	}

	public function testFilteredTotalsAndFacetsCountBeyondThePageLimit(): void
	{
		// Live regression (2026-12-29): the foreign tab said 50 while the
		// ledger held 71 — the facet and the filtered total were counted over
		// the page window, not the matching world.
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1003),
			$this->foreignRow(2, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1002),
			$this->foreignRow(3, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1001),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 2, 0, null, null, 'skip_ocred_by_suspected_foreign');

		$this->assertCount(2, $result['rows'], 'the page still slices to the limit');
		$this->assertSame(3, $result['total'], 'the total counts every matching row');
		$this->assertSame(3, $result['facets']['reason']['skip_ocred_by_suspected_foreign']);
		$this->assertSame(3, $result['facets']['foreign']['genius-scan']['count']);
	}

	public function testFilterBulkRetryClassifiesTheLedgerOnceForAllIds(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(1, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1003),
			$this->foreignRow(2, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1002),
			$this->foreignRow(3, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1001),
		];
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->retryFiltered('alice', 'skip_ocred_by_suspected_foreign', 'Genius Scan');

		$this->assertSame([1, 2, 3], $result['accepted_ids']);
		$this->assertSame(1, count($outcomes->ledgerCalls), 'one classified() pass for the whole batch, not one per id');
	}

	public function testSameNumericIdInBothNamespacesRetriesBothRows(): void
	{
		$timeoutJob = new Job();
		$timeoutJob->setId(100);
		$timeoutJob->setPath('/alice/files/timeout.pdf');
		$timeoutJob->setReasonCode('error_provider_timed_out');
		$timeoutJob->setFileId(9001);

		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturnCallback(
			static fn (int $id): ?Job => $id === 100 ? $timeoutJob : null,
		);

		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [
			$this->foreignRow(100, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1010),
		];
		$attention = $this->attentionWith($jobs);
		$attention->rows = [$this->jobRow(100, 'error_provider_timed_out', 1020)];
		$mine = new Mine($attention, $outcomes);

		$result = $mine->retry('alice', [
			['id' => 100, 'origin' => 'job'],
			['id' => 100, 'origin' => 'ledger'],
		]);

		$this->assertSame(2, $result['retried'], 'both namespace rows retry; neither is dropped by the id collision');
	}

	public function testFileOriginIdRefusesWithoutTouchingTheJobTable(): void
	{
		$timeoutJob = new Job();
		$timeoutJob->setId(55);
		$timeoutJob->setPath('/alice/files/timeout.pdf');
		$timeoutJob->setReasonCode('error_provider_timed_out');
		$timeoutJob->setFileId(55);

		$lookedUp = [];
		$jobs = $this->createMock(JobStore::class);
		$jobs->method('getById')->willReturnCallback(static function (int $id) use ($timeoutJob, &$lookedUp): ?Job {
			$lookedUp[] = $id;
			return $id === 55 ? $timeoutJob : null;
		});

		$mine = new Mine($this->attentionWith($jobs), $this->outcomesWithAttention());

		$result = $mine->retry('alice', [['id' => 55, 'origin' => 'file']]);

		$this->assertSame([], $result['accepted_ids']);
		$this->assertSame([55], $result['refused_ids']);
		$this->assertNotContains(55, $lookedUp, 'a file-origin id must never reach the job table');
	}

	public function testFilteredTotalIsTheWorldCountNotThePageWindow(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [];
		for ($i = 1; $i <= 3; $i++) {
			$outcomes->ledger[] = $this->foreignRow($i, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1000 + $i);
		}
		$mine = new Mine($this->attentionWith(), $outcomes);

		$result = $mine->list('alice', 2, 0, null, null, 'skip_ocred_by_suspected_foreign');

		$this->assertSame(3, $result['total']);
		$this->assertCount(2, $result['rows']);
	}

	public function testFilterBulkRetryResolvesEveryMatchingIdBeyondTheHorizon(): void
	{
		$outcomes = $this->outcomesWithAttention();
		$outcomes->ledger = [];
		for ($i = 1; $i <= 3; $i++) {
			$outcomes->ledger[] = $this->foreignRow($i, 'Genius Scan', 'skip_ocred_by_suspected_foreign', 1000 + $i);
		}
		$mine = new SmallHorizonMine($this->attentionWith(), $outcomes);

		$result = $mine->retryFiltered('alice', 'skip_ocred_by_suspected_foreign', 'Genius Scan');

		$this->assertSame([1, 2, 3], $result['accepted_ids'], 'paging must reach every matching id, not just the first page');
	}
}

class SmallHorizonMine extends Mine
{
	protected const MAX_ROWS = 2;
}
