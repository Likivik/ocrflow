<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Table;
use OCA\OcrFlow\Migration\Version001024Date20261221000000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * [unit] foreign_source lands on the file ledger only, nullable.
 */
class Schema001024Test extends TestCase
{
	/** @var array<string, Table> */
	private array $tables = [];

	private function migrate(bool $withColumn = false): void
	{
		$files = new Table('ocrflow_files');
		$files->addColumn('file_id', 'bigint', ['notnull' => true]);
		if ($withColumn) {
			$files->addColumn('foreign_source', 'string', ['length' => 512, 'notnull' => false]);
		}
		$jobs = new Table('ocrflow_jobs');
		$jobs->addColumn('id', 'bigint', ['notnull' => true]);
		$this->tables = ['ocrflow_files' => $files, 'ocrflow_jobs' => $jobs];

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnCallback(fn (string $name): Table => $this->tables[$name]);

		$migration = new Version001024Date20261221000000($this->createMock(IDBConnection::class));
		$result = $migration->changeSchema($this->createMock(IOutput::class), fn (): ISchemaWrapper => $schema, []);
		$this->assertNotNull($result);
	}

	public function testForeignSourceLandsOnFilesNullableWithMaxLength(): void
	{
		$this->migrate();
		$table = $this->tables['ocrflow_files'];
		$this->assertTrue($table->hasColumn('foreign_source'));
		$column = $table->getColumn('foreign_source');
		$this->assertFalse($column->getNotnull(), 'legacy rows have no foreign_source');
		$this->assertSame(512, $column->getLength());
	}

	public function testJobsTableIsUntouched(): void
	{
		$this->migrate();
		$this->assertFalse($this->tables['ocrflow_jobs']->hasColumn('foreign_source'), 'foreign_source belongs to the file ledger only');
	}

	public function testTheMigrationIsIdempotent(): void
	{
		$this->migrate(true);
		$this->assertTrue($this->tables['ocrflow_files']->hasColumn('foreign_source'));
		$this->assertSame(512, $this->tables['ocrflow_files']->getColumn('foreign_source')->getLength());
	}
}
