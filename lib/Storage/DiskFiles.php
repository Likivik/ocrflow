<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Storage;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Which files on disk are ours to consider — once.
 *
 * Before this class the same predicate existed three times: once to list ids
 * (`Queue::diskFileIds()`), once to count zero-byte files, once to count TIFFs.
 * Three copies meant three chances to disagree, and a report whose block totals
 * did not add up to the same set it was counting.
 *
 * The scopes are deliberately separate rather than one query split three ways:
 * `processable` pins `size > 0` and the readable extensions, `empty` needs
 * `size = 0`, and `unreadable` is TIFF — a format that is deliberately *not* in
 * `READABLE_EXTS`. Splitting `processable` would report zero for the other two.
 */
class DiskFiles
{
	private const IN_CHUNK = 900;
	/** Extensions the pipeline reads. Mirrors `Queue::READABLE_EXTS`. */
	public const READABLE_EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'];

	/** Extensions we can see but cannot read yet. */
	public const UNREADABLE_EXTS = ['tif', 'tiff'];

	public function __construct(private IDBConnection $db)
	{
	}

	/**
	 * The user's own file tree: their storage, under `files/`.
	 *
	 * Adds the `storages` join, so callers must use it on a builder whose first
	 * table is aliased `$alias` (default `f`) and must not have joined `storages`
	 * themselves.
	 */
	public function constrain(IQueryBuilder $qb, string $uid, string $alias = 'f'): void
	{
		$qb->innerJoin($alias, 'storages', 'storages', $qb->expr()->eq('storages.numeric_id', $alias . '.storage'))
			->andWhere($qb->expr()->eq('storages.id', $qb->createNamedParameter('home::' . $uid)))
			->andWhere($qb->expr()->like($alias . '.path', $qb->createNamedParameter('files/%')));
	}

	/**
	 * Files we are willing to read: non-empty, known extension.
	 */
	public function processableOnly(IQueryBuilder $qb, string $alias = 'f'): void
	{
		$qb->andWhere($qb->expr()->gt($alias . '.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(...$this->extensionPredicates($qb, self::READABLE_EXTS, $alias)));
	}

	/**
	 * Files with no content: in a format we read, but zero bytes.
	 */
	public function emptyOnly(IQueryBuilder $qb, string $alias = 'f'): void
	{
		$qb->andWhere($qb->expr()->eq($alias . '.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(...$this->extensionPredicates($qb, self::READABLE_EXTS, $alias)));
	}

	/**
	 * Files on disk in a format the pipeline does not read (TIFF today).
	 */
	public function unreadableOnly(IQueryBuilder $qb, string $alias = 'f'): void
	{
		$qb->andWhere($qb->expr()->gt($alias . '.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(...$this->extensionPredicates($qb, self::UNREADABLE_EXTS, $alias)));
	}

	public function processableCount(string $uid): int
	{
		return $this->count($uid, fn (IQueryBuilder $qb, string $alias) => $this->processableOnly($qb, $alias));
	}

	public function emptyCount(string $uid): int
	{
		return $this->count($uid, fn (IQueryBuilder $qb, string $alias) => $this->emptyOnly($qb, $alias));
	}

	public function unreadableCount(string $uid): int
	{
		return $this->count($uid, fn (IQueryBuilder $qb, string $alias) => $this->unreadableOnly($qb, $alias));
	}

	/**
	 * The ids in the processable scope, keyed for set operations.
	 *
	 * Still an id list, and still O(files) — it is what the batch selector needs
	 * (it must hand individual files to `enqueue()`), not what the report reads.
	 *
	 * @return array<int, int>
	 */
	public function ids(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.fileid')->from('filecache', 'f');
		$this->constrain($qb, $uid);
		$this->processableOnly($qb);
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[(int) $row['fileid']] = 1;
		}
		return $out;
	}

	/**
	 * @param list<string> $extensions
	 * @return list<\OCP\DB\QueryBuilder\ICompositeExpression|string>
	 */
	private function extensionPredicates(IQueryBuilder $qb, array $extensions, string $alias): array
	{
		$out = [];
		foreach ($extensions as $ext) {
			$out[] = $qb->expr()->like($qb->func()->lower($alias . '.name'), $qb->createNamedParameter('%.' . $ext));
		}
		return $out;
	}

	/**
	 * Zero-byte files in the caller's live tree, newest first.
	 *
	 * The panel denominator excludes them, so they have no other door onto
	 * the personal list; this is a file fact, not a job.
	 *
	 * @return array{rows: list<array{file_id: int, path: string, mtime: int}>, total: int}
	 */
	public function emptyRows(string $uid, int $limit, int $offset = 0, ?string $search = null): array
	{
		$limit = max(1, $limit);
		$offset = max(0, $offset);

		$qb = $this->db->getQueryBuilder();
		$qb->select('f.fileid', 'f.path', 'f.size', 'f.mtime')
			->from('filecache', 'f');
		$this->constrain($qb, $uid);
		$this->emptyOnly($qb);
		$this->searchOnly($qb, $search);
		$qb->orderBy('f.mtime', 'DESC')
			->addOrderBy('f.fileid', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		$rows = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$rows[] = [
				'file_id' => (int) $row['fileid'],
				'path' => (string) $row['path'],
				'mtime' => (int) $row['mtime'],
			];
		}

		$count = $this->db->getQueryBuilder();
		$count->selectAlias($count->func()->count('*'), 'n')->from('filecache', 'f');
		$this->constrain($count, $uid);
		$this->emptyOnly($count);
		$this->searchOnly($count, $search);

		return ['rows' => $rows, 'total' => (int) $count->executeQuery()->fetchOne()];
	}

	/**
	 * The same substring rule the two worklist queries use.
	 */
	private function searchOnly(IQueryBuilder $qb, ?string $search): void
	{
		$search = trim((string) $search);
		if ($search === '') {
			return;
		}
		$qb->andWhere($qb->expr()->like(
			'f.path',
			$qb->createNamedParameter('%' . $this->db->escapeLikeParameter($search) . '%'),
		));
	}

	/**
	 * @param callable(IQueryBuilder, string): void $scope
	 */
	private function count(string $uid, callable $scope): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'n')->from('filecache', 'f');
		$this->constrain($qb, $uid);
		$scope($qb, 'f');
		return (int) $qb->executeQuery()->fetchOne();
	}

	public function rows(array $fileIds): array
	{
		$out = [];
		foreach (array_chunk($fileIds, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid', 'path', 'size', 'etag', 'mtime')
				->from('filecache')
				->where($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$out[] = [
					'fileId' => (int) $row['fileid'],
					'path' => (string) $row['path'],
					'size' => (int) $row['size'],
					'etag' => (string) $row['etag'],
					'mtime' => (int) $row['mtime'],
				];
			}
		}
		return $out;
	}
}
