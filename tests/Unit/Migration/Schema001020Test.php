<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Table;
use OCA\OcrFlow\Migration\Version001020Date20261203070000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The old overloaded column is dropped only after 001019 copied it.
 */
class Schema001020Test extends TestCase
{
	/** @var array<string, Table> */
	private array $tables = [];

	private function runMigration(): void
	{
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(
			fn (string $name): bool => array_key_exists($name, $this->tables)
		);
		$schema->method('getTable')->willReturnCallback(
			fn (string $name): Table => $this->tables[$name]
		);

		$result = (new Version001020Date20261203070000())->changeSchema(
			$this->createMock(IOutput::class),
			fn (): ISchemaWrapper => $schema,
			[],
		);
		$this->assertNotNull($result, 'the migration must report a schema change');
	}

	protected function setUp(): void
	{
		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			$table = new Table($name);
			$table->addColumn('engine_version', 'string', ['length' => 32, 'notnull' => false]);
			$table->addColumn('engine_runtime_version', 'string', ['length' => 64, 'notnull' => false]);
			$this->tables[$name] = $table;
		}
		$this->runMigration();
	}

	public function testEveryTableDropsTheOverloadedColumn(): void
	{
		foreach (['ocrflow_files', 'ocrflow_pending_results'] as $name) {
			$table = $this->tables[$name];
			$this->assertFalse($table->hasColumn('engine_version'), $name . ' kept the ambiguous column');
			$this->assertTrue($table->hasColumn('engine_runtime_version'), $name . ' lost the replacement');
		}
	}
}
