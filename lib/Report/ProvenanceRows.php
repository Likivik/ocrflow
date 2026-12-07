<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Report;

use OCA\OcrFlow\Service\OutcomeCatalog;

/**
 * Collapse raw provenance rows that differ only by runtime version.
 *
 * The report keeps one row per provenance tuple. A panel row is one reader:
 * two patch releases of the same runtime are one row. Rows that differ in
 * engine, API, runtime name or model stay apart: those are different readers.
 *
 * The panel prints the reader name only. Version detail is not shown, except
 * for a short native title on a row whose version is below the quality bar.
 */
final class ProvenanceRows
{
	/**
	 * @param list<array{engine: ?string, engine_api?: ?string, engine_runtime_name?: ?string, engine_runtime_version?: ?string, engine_model?: ?string, count: int}> $rows
	 * @param null|callable(?string, ?string): bool $belowBar
	 * @return list<array{key: string, label: string, count: int, title: ?string, below_bar: bool}>
	 */
	public static function collapse(
		array $rows,
		string $labelSuffix = '',
		string $keyPrefix = '',
		?callable $belowBar = null,
	): array {
		$groups = [];
		foreach ($rows as $row) {
			$engine = $row['engine'] ?? null;
			$api = $row['engine_api'] ?? null;
			$runtimeName = $row['engine_runtime_name'] ?? null;
			$version = $row['engine_runtime_version'] ?? null;
			$model = $row['engine_model'] ?? null;

			$key = $keyPrefix . OutcomeCatalog::provenanceKey($engine, $api, $runtimeName, null, $model);
			$groups[$key] ??= [
				'engine' => $engine,
				'engine_model' => $model,
				'count' => 0,
				'below' => false,
			];

			$groups[$key]['count'] += (int) $row['count'];

			if ($belowBar !== null && $engine !== null && $version !== null && !$belowBar($engine, $version)) {
				$groups[$key]['below'] = true;
			}
		}

		$out = [];
		foreach ($groups as $key => $group) {
			$out[] = CategoryRow::of(
				$key,
				OutcomeCatalog::readerName($group['engine'], $group['engine_model']) . $labelSuffix,
				$group['count'],
				$group['below'] ? 'This runtime version is below the quality bar.' : null,
				$group['below'],
			);
		}

		usort($out, static function (array $a, array $b): int {
			return ($b['count'] <=> $a['count'])
				?: (($a['label'] ?? '') <=> ($b['label'] ?? ''))
				?: (($a['key'] ?? '') <=> ($b['key'] ?? ''));
		});

		return $out;
	}
}
