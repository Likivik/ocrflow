<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Report;

use OCA\OcrFlow\Service\OutcomeCatalog;

/**
 * Collapse raw provenance rows into panel rows.
 *
 * The report keeps one row per provenance tuple. A panel row is one reader:
 * two patch releases of the same runtime are one row, and so are two API or
 * runtime-name tuples that print the same reader name. A person counting the
 * panel sees labels, not tuples: identical labels are identical rows. The
 * provenance detail of the merged tuples rides in the native title.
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
				'api' => $api,
				'runtime_name' => $runtimeName,
			];

			$groups[$key]['count'] += (int) $row['count'];

			if ($belowBar !== null && $engine !== null && $version !== null && !$belowBar($engine, $version)) {
				$groups[$key]['below'] = true;
			}
		}

		$readers = [];
		foreach ($groups as $key => $group) {
			$label = OutcomeCatalog::readerName($group['engine'], $group['engine_model']) . $labelSuffix;
			$readers[$label] ??= [
				'key' => $key,
				'count' => 0,
				'below' => false,
				'provenance' => [],
				'groups' => 0,
			];
			$readers[$label]['count'] += $group['count'];
			$readers[$label]['groups'] += 1;
			$readers[$label]['below'] = $readers[$label]['below'] || $group['below'];
			$desc = implode('/', array_filter([$group['api'], $group['runtime_name']], static fn ($v) => $v !== null && $v !== ''));
			if ($desc !== '') {
				$readers[$label]['provenance'][$desc] = true;
			}
		}

		$out = [];
		foreach ($readers as $label => $reader) {
			$title = null;
			if ($reader['below']) {
				$title = 'This runtime version is below the quality bar.';
			} elseif ($reader['groups'] > 1 && $reader['provenance'] !== []) {
				$title = 'Same reader, also recorded via ' . implode(' and ', array_keys($reader['provenance'])) . '.';
			}
			$out[] = CategoryRow::of(
				$keyPrefix . $label,
				$label,
				$reader['count'],
				$title,
				$reader['below'],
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
