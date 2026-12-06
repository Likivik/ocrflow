<?php

declare(strict_types=1);

namespace OCA\OcrFlow\Tests\Unit\Report;

use OCA\OcrFlow\Report\ProvenanceRows;
use PHPUnit\Framework\TestCase;

class ProvenanceRowsTest extends TestCase
{
	public function testTwoVersionsOfOneReaderCollapseIntoOneRow(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2289],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 357],
		], '', 'read|');

		$this->assertCount(1, $rows);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision', $rows[0]['label']);
		$this->assertSame(2646, $rows[0]['count']);
		$this->assertSame('Versions: 3.16.0 (2289), 3.15.0 (357)', $rows[0]['title']);
	}

	public function testDifferentApisStaySeparate(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v2', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 1],
		], '', 'read|');

		$this->assertCount(2, $rows);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision', $rows[0]['label']);
		$this->assertSame('Google · google.cloud.vision_v2 · google-cloud-vision', $rows[1]['label']);
	}

	public function testDifferentModelsStaySeparate(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M3', 'count' => 2],
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M2', 'count' => 1],
		], '', 'read|');

		$this->assertCount(2, $rows);
		$this->assertSame('MiniMax · MiniMax-M3', $rows[0]['label']);
		$this->assertSame('MiniMax · MiniMax-M2', $rows[1]['label']);
	}

	public function testNoTextRowsKeepTheSameReaderAndVersionDetail(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 8],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 3],
		], ', no text to transcribe', 'no_text|');

		$this->assertCount(1, $rows);
		$this->assertSame('Google · google.cloud.vision_v1 · google-cloud-vision, no text to transcribe', $rows[0]['label']);
		$this->assertSame(11, $rows[0]['count']);
		$this->assertSame('Versions: 3.16.0 (8), 3.15.0 (3)', $rows[0]['title']);
	}

	public function testAnUnrecordedVersionIsCountedInTheTooltip(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 1],
		], '', 'read|');

		$this->assertSame(3, $rows[0]['count']);
		$this->assertSame('Versions: 3.16.0 (2), not recorded (1)', $rows[0]['title']);
	}

	public function testABelowBarVersionIsNamedInTheTooltip(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 1],
		], '', 'read|', static fn (string $engine, string $version): bool => $version !== '3.15.0');

		$this->assertTrue($rows[0]['below_bar']);
		$this->assertStringContainsString('3.15.0 (1) — below bar', $rows[0]['title']);
	}
}
