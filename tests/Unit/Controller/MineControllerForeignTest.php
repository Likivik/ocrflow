<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Controller;

use OCA\OcrFlow\Controller\MineController;
use OCA\OcrFlow\Service\Mine;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Storage\Ledger;
use OCA\OcrFlow\Tests\Unit\Service\StoreAttention;
use OCA\OcrFlow\Tests\Unit\Service\StoreOutcomes;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The /mine endpoint contract for foreign_source filters and filter bulk retry.
 */
class MineControllerForeignTest extends TestCase
{
	/** @param array<string, mixed> $params */
	private function controller(StoreAttention $attention, array $params = [], ?StoreOutcomes $outcomes = null): MineController
	{
		$session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturn($user);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $params) ? $params[$key] : $default,
		);
		$request->method('passesCSRFCheck')->willReturn(true);

		return new MineController('ocrflow', $request, new Mine($attention, $outcomes ?? new StoreOutcomes([], [], $this->attention())), $session);
	}

	private function attention(): StoreAttention
	{
		return new StoreAttention(
			$this->createMock(JobStore::class),
			$this->createMock(Ledger::class),
			$this->createMock(EnqueueService::class),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function ledgerRow(): array
	{
		return [
			'id' => 1, 'file_id' => 1, 'path' => '/alice/files/a.pdf', 'status' => 'skipped',
			'reason' => 'skip_ocred_by_suspected_foreign', 'engine' => null, 'engine_version' => null,
			'etag' => 'e1', 'updated_at' => 1000, 'foreign_source' => 'Genius Scan',
		];
	}

	public function testListReturnsFacetsAndAcceptsBothFilterParams(): void
	{
		$outcomes = new StoreOutcomes([], [], $this->attention());
		$outcomes->ledger = [$this->ledgerRow()];

		$response = $this->controller($this->attention(), [
			'reason' => 'skip_ocred_by_suspected_foreign',
			'foreign_source' => 'Genius Scan',
		], $outcomes)->index();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertArrayHasKey('facets', $data);
		$this->assertSame(1, $data['facets']['reason']['skip_ocred_by_suspected_foreign']);
		$this->assertSame('Genius Scan', $data['facets']['foreign']['genius-scan']['label']);
		$this->assertCount(1, $data['rows']);
	}

	public function testBulkRetryAcceptsFilterWithoutIds(): void
	{
		$outcomes = new StoreOutcomes([], [], $this->attention());
		$outcomes->ledger = [$this->ledgerRow()];

		$response = $this->controller($this->attention(), [
			'filter' => ['reason' => 'skip_ocred_by_suspected_foreign', 'foreign_source' => 'Genius Scan'],
		], $outcomes)->retry();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertArrayHasKey('accepted_ids', $data);
		$this->assertArrayHasKey('refused_ids', $data);
		$this->assertSame([1], $data['accepted_ids']);
	}

	public function testBulkRetryStillRequiresIdsOrFilter(): void
	{
		$response = $this->controller($this->attention(), [])->retry();
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
