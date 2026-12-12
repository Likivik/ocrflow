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
		$this->assertSame('Google Cloud Vision', $rows[0]['label']);
		$this->assertSame(2646, $rows[0]['count']);
		$this->assertNull($rows[0]['title']);
		$this->assertFalse($rows[0]['below_bar']);
	}

	public function testDifferentApisWithTheSameReaderPrintOneRow(): void
	{
		// The panel prints the reader name only. Two provenance tuples that
		// render the same name are one row to the person counting: the split
		// rides in the title, never as a second identical label.
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2059],
			['engine' => 'google', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 43],
		], '', 'read|');

		$this->assertCount(1, $rows);
		$this->assertSame('Google Cloud Vision', $rows[0]['label']);
		$this->assertSame(2102, $rows[0]['count']);
		$this->assertStringContainsString('google.cloud.vision_v1', $rows[0]['title'] ?? '');
	}

	public function testDifferentModelsStaySeparate(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M3', 'count' => 2],
			['engine' => 'minimax', 'engine_api' => null, 'engine_runtime_name' => null, 'engine_runtime_version' => null, 'engine_model' => 'MiniMax-M2', 'count' => 1],
		], '', 'read|');

		$this->assertCount(2, $rows);
		$this->assertSame('MiniMax M3', $rows[0]['label']);
		$this->assertSame('MiniMax M2', $rows[1]['label']);
	}

	public function testNoTextRowsKeepTheSameReader(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 8],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 3],
		], ', no text found', 'no_text|');

		$this->assertCount(1, $rows);
		$this->assertSame('Google Cloud Vision, no text found', $rows[0]['label']);
		$this->assertSame(11, $rows[0]['count']);
		$this->assertNull($rows[0]['title']);
	}

	public function testAnUnrecordedVersionStillCounts(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => null, 'engine_model' => null, 'count' => 1],
		], '', 'read|');

		$this->assertSame(3, $rows[0]['count']);
		$this->assertNull($rows[0]['title']);
	}

	public function testABelowBarVersionMarksTheRow(): void
	{
		$rows = ProvenanceRows::collapse([
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.16.0', 'engine_model' => null, 'count' => 2],
			['engine' => 'google', 'engine_api' => 'google.cloud.vision_v1', 'engine_runtime_name' => 'google-cloud-vision', 'engine_runtime_version' => '3.15.0', 'engine_model' => null, 'count' => 1],
		], '', 'read|', static fn (string $engine, string $version): bool => $version !== '3.15.0');

		$this->assertTrue($rows[0]['below_bar']);
		$this->assertSame('This runtime version is below the quality bar.', $rows[0]['title']);
	}
}
