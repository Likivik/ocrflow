<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Report;

use OCA\OcrFlow\Service\OutcomeCatalog;

/**
 * Collapse raw provenance rows that differ only by runtime version.
 *
 * The report keeps one row per five-fact provenance tuple. A panel row is one
 * reader: two patch releases of the same runtime are one row, with the version
 * split carried in the tooltip. Rows that differ in engine, API, runtime name
 * or model stay apart: those are different readers.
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
				'engine_api' => $api,
				'engine_runtime_name' => $runtimeName,
				'engine_model' => $model,
				'count' => 0,
				'versions' => [],
				'below' => false,
			];

			$groups[$key]['count'] += (int) $row['count'];
			$versionKey = $version ?? '';
			$groups[$key]['versions'][$versionKey] ??= ['count' => 0, 'below' => false];
			$groups[$key]['versions'][$versionKey]['count'] += (int) $row['count'];

			if ($belowBar !== null && $engine !== null && $version !== null && !$belowBar($engine, $version)) {
				$groups[$key]['versions'][$versionKey]['below'] = true;
				$groups[$key]['below'] = true;
			}
		}

		$out = [];
		foreach ($groups as $key => $group) {
			$out[] = CategoryRow::of(
				$key,
				OutcomeCatalog::provenance(
					$group['engine'],
					$group['engine_api'],
					$group['engine_runtime_name'],
					null,
					$group['engine_model'],
				) . $labelSuffix,
				$group['count'],
				self::versionTitle($group['versions']),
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

	/**
	 * @param array<string, array{count: int, below: bool}> $versions
	 */
	private static function versionTitle(array $versions): ?string
	{
		if ($versions === []) {
			return null;
		}

		uksort($versions, static function ($a, $b) use ($versions): int {
			return ($versions[$b]['count'] <=> $versions[$a]['count'])
				?: ($b <=> $a);
		});

		$parts = [];
		foreach ($versions as $version => $info) {
			$part = ($version === '' ? 'not recorded' : $version) . ' (' . $info['count'] . ')';
			if ($info['below']) {
				$part .= ' — below bar';
			}
			$parts[] = $part;
		}

		return 'Versions: ' . implode(', ', $parts);
	}
}
