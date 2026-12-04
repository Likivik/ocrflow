<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Table;
use OCA\OcrFlow\Migration\Version001019Date20261203060000;
use OCP\DB\IResult;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The provenance schema: five separate facts, not one overloaded column.
 *
 * Catches: adding a fact to only one table, dropping the old column before
 * the copy step, and labelling rows with anything but the known Google API.
 */
class Schema001019Test extends TestCase
{
	/** @var array<string, Table> */
	private array $tables = [];

	private function cleanConnection(int $uncopied = 0): IDBConnection
	{
		$result = $this->createMock(IResult::class);
		$result->method('fetchOne')->willReturn($uncopied);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('executeQuery')->willReturn($result);
		return $connection;
	}

	protected function setUp(): void
	{
		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			$table = new Table($name);
			$table->addColumn('engine_version', 'string', ['length' => 32, 'notnull' => false]);
			$this->tables[$name] = $table;
		}

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(
			fn (string $name): bool => array_key_exists($name, $this->tables)
		);
		$schema->method('getTable')->willReturnCallback(
			fn (string $name): Table => $this->tables[$name]
		);

		$migration = new Version001019Date20261203060000($this->createMock(IDBConnection::class));
		$result = $migration->changeSchema(
			$this->createMock(IOutput::class),
			fn (): ISchemaWrapper => $schema,
			[],
		);
		$this->assertNotNull($result, 'the migration must report a schema change');
	}

	public function testEveryTableAddsTheRuntimeVersionAndKeepsTheOldColumnFor001020(): void
	{
		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			$table = $this->tables[$name];
			$this->assertTrue($table->hasColumn('engine_version'), $name . ' must keep the old column for the copy step');
			$this->assertTrue($table->hasColumn('engine_runtime_version'), $name . ' lost the runtime version');
		}
	}

	public function testEveryFactLandsOnBothTablesNullable(): void
	{
		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			$table = $this->tables[$name];
			foreach (['engine_api', 'engine_runtime_name', 'engine_model'] as $column) {
				$this->assertTrue($table->hasColumn($column), $name . ' is missing ' . $column);
				$this->assertFalse($table->getColumn($column)->getNotnull(), $column . ' must stay nullable');
			}
		}
	}

	public function testTheBackfillsNameOnlyFactsTheAppKnows(): void
	{
		$queries = [];
		$connection = $this->cleanConnection();
		$connection->method('executeStatement')->willReturnCallback(
			function (string $sql, array $params = []) use (&$queries): int {
				$queries[] = [$sql, $params];
				return 0;
			}
		);
		$output = $this->createMock(IOutput::class);

		$migration = new Version001019Date20261203060000($connection);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);

		$migration->postSchemaChange($output, fn (): ISchemaWrapper => $schema, []);

		$this->assertCount(4, $queries, 'copy + Google label on each of the two tables');
		foreach ([0, 2] as $offset) {
			$this->assertStringContainsString('engine_runtime_version` = `engine_version', $queries[$offset][0]);
			$this->assertStringContainsString('engine_api', $queries[$offset + 1][0]);
			$this->assertStringContainsString('engine_runtime_name', $queries[$offset + 1][0]);
			$this->assertSame('google.cloud.vision_v1', $queries[$offset + 1][1]['api']);
			$this->assertSame('google-cloud-vision', $queries[$offset + 1][1]['runtimeName']);
			$this->assertSame('google', $queries[$offset + 1][1]['engine']);
		}
	}

	public function testTheOldValuesAreCopiedBeforeTheColumnIsDropped(): void
	{
		$queries = [];
		$connection = $this->cleanConnection();
		$connection->method('executeStatement')->willReturnCallback(
			function (string $sql) use (&$queries): int {
				$queries[] = $sql;
				return 1;
			}
		);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);

		(new Version001019Date20261203060000($connection))->postSchemaChange(
			$this->createMock(IOutput::class),
			fn (): ISchemaWrapper => $schema,
			[],
		);

		$this->assertCount(4, $queries, 'copy + Google label for each table');
		$this->assertStringContainsString('SET `engine_runtime_version` = `engine_version`', $queries[0]);
		$this->assertStringContainsString('SET `engine_runtime_version` = `engine_version`', $queries[2]);
	}

	public function testRefusesWhenTheCopyLeavesRowsUncopied(): void
	{
		$connection = $this->cleanConnection(2);
		$connection->method('executeStatement')->willReturn(0);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('still has 2 uncopied engine_version row(s)');
		(new Version001019Date20261203060000($connection))->postSchemaChange(
			$this->createMock(IOutput::class),
			fn (): ISchemaWrapper => $schema,
			[],
		);
	}
}
