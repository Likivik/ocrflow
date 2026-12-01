<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Service;

use OCA\OcrFlow\Service\SpendPolicy;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The pre-run estimate: exact pages when known, bytes only as fallback.
 *
 * A 92 MB, 8-page design deck was estimated as 1,846 pages and blocked the
 * claim. The exact count must always win; the size heuristic survives only
 * for files whose page count cannot be read.
 */
class SpendPolicyTest extends TestCase
{
	public function testExactPageCountWinsOverSize(): void
	{
		$policy = new SpendPolicy();

		self::assertSame(8, $policy->estimatePages(92_298_466, 8));
	}

	public function testSizeIsOnlyTheFallback(): void
	{
		$policy = new SpendPolicy();

		self::assertSame(2, $policy->estimatePages(100_000, null));
	}

	public function testMinimumIsOne(): void
	{
		$policy = new SpendPolicy();

		self::assertSame(1, $policy->estimatePages(0, null));
	}

	public function testZeroPagesFallsBackToSize(): void
	{
		$policy = new SpendPolicy();

		self::assertSame(20, $policy->estimatePages(1_000_000, 0));
	}
}
