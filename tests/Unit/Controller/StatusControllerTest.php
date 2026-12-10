<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Controller;

use OCA\OcrFlow\Controller\StatusController;
use OCA\OcrFlow\Db\Job;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCA\OcrFlow\Report\PanelReport;
use OCA\OcrFlow\Service\AccessGate;
use OCA\OcrFlow\Service\EnginePolicy;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The user plane must only ever describe the caller's own files.
 *
 * The defect these pin: `job($id)` and `file($path)` answered for ANY job and
 * ANY path, so a signed-in user could enumerate other people's documents by
 * guessing ids or paths and read back the path, the error text, the engine and
 * the page count. The rule is that "does not exist" and "not yours" give the
 * same answer — a difference is itself a disclosure.
 */
class StatusControllerTest extends TestCase
{
    private function config(string $engine = 'tesseract'): IConfig
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = ''): string => $key === 'engine'
                ? $engine
                : $default,
        );
        $config->method('getUserValue')->willReturn('0');

        return $config;
    }

    private function controller(?IUser $user, JobStore $jobStore, EnqueueService $enqueue, ?IRequest $request = null, ?PanelReport $report = null): StatusController
    {
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);

        $config = $this->config();
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isInGroup')->willReturn(true);

        return new StatusController(
            'ocrflow',
            $request ?? $this->createMock(IRequest::class),
            $jobStore,
            $enqueue,
            $this->createMock(IJobList::class),
            $session,
            new AccessGate($config, $groups),
            new EnginePolicy($config),
            $report ?? $this->panelReport(),
            new \OCA\OcrFlow\Tests\Unit\Storage\StoreJournal($this->createMock(\OCP\IDBConnection::class), 2000),
			new \OCA\OcrFlow\Service\SpendPolicy(null),
        );
    }

    private function panelReportWith(array $report): PanelReport
    {
        $mock = $this->createMock(PanelReport::class);
        $mock->method('forUser')->willReturn($report);
        $mock->method('pageStatsFor')->willReturn(['avg_pages' => null, 'samples' => 0, 'per_minute' => null]);

        return $mock;
    }

    /**
     * A report that counts nothing: these tests are about the other endpoints.
     */
    private function panelReport(): PanelReport
    {
        $report = $this->createMock(PanelReport::class);
        $report->method('forUser')->willReturn([
			'total' => 0, 'never_processed' => 0, 'empty' => 0, 'unreadable_format' => 0,
			'queue' => ['queued' => 0, 'claimed' => 0], 'by_code' => [],
			'read_by_engine' => [], 'no_text_by_engine' => [],
		]);
        return $report;
    }

    private function user(string $uid): IUser
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);

        return $user;
    }

    private function job(string $path): Job
    {
        $job = new Job();
        $job->setId(7);
        $job->setPath($path);
        $job->setStatus('done');
        $job->setEngine('tesseract');

        return $job;
    }

    public function testAJobOfAnotherUserAnswersNotFound(): void
    {
        $jobStore = $this->createMock(\OCA\OcrFlow\Storage\JobStore::class);
        $enqueue = $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class);
        $jobStore->method('getById')->willReturn($this->job('bob/files/secret.pdf'));

        $response = $this->controller($this->user('alice'), $jobStore, $enqueue)->job(7);

        // The same status and body as a genuinely missing job: a guessed id
        // must not reveal that it exists and belongs to someone else.
        $this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
        $this->assertSame(['message' => 'no such job'], $response->getData());
    }

    public function testOwnJobIsReturned(): void
    {
        $jobStore = $this->createMock(\OCA\OcrFlow\Storage\JobStore::class);
        $enqueue = $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class);
        $jobStore->method('getById')->willReturn($this->job('alice/files/mine.pdf'));

        $response = $this->controller($this->user('alice'), $jobStore, $enqueue)->job(7);

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame('alice/files/mine.pdf', $response->getData()['path']);
    }

    public function testAMissingJobAnswersNotFound(): void
    {
        $jobStore = $this->createMock(\OCA\OcrFlow\Storage\JobStore::class);
        $enqueue = $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class);
        $jobStore->method('getById')->willReturn(null);

        $this->assertSame(
            Http::STATUS_NOT_FOUND,
            $this->controller($this->user('alice'), $jobStore, $enqueue)->job(999)->getStatus(),
        );
    }

    public function testNoSessionIsForbidden(): void
    {
        $this->expectException(OCSForbiddenException::class);
        $this->controller(null, $this->createMock(\OCA\OcrFlow\Storage\JobStore::class), $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class))->job(7);
    }

    public function testFileStatusOfAForeignPathLeaksNothing(): void
    {
        $jobStore = $this->createMock(\OCA\OcrFlow\Storage\JobStore::class);
        $enqueue = $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class);
        $jobStore->expects($this->never())->method('findByPath');

        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'path'
                ? 'bob/files/secret.pdf'
                : $default,
        );

        $data = $this->controller($this->user('alice'), $jobStore, $enqueue, $request)->file()->getData();

        // Indistinguishable from a file that was never queued.
        $this->assertSame('unknown', $data['status']);
        $this->assertArrayNotHasKey('engine', $data);
    }

    public function testFileStatusOfOwnPathIsAnswered(): void
    {
        $jobStore = $this->createMock(\OCA\OcrFlow\Storage\JobStore::class);
        $enqueue = $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class);
        $jobStore->method('findByPath')->willReturn($this->job('alice/files/mine.pdf'));

        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'path'
                ? 'alice/files/mine.pdf'
                : $default,
        );

        $data = $this->controller($this->user('alice'), $jobStore, $enqueue, $request)->file()->getData();

        $this->assertSame('done', $data['status']);
        $this->assertSame('tesseract', $data['engine']);
    }

    public function testSummaryCountsEveryFileExactlyOnce(): void
    {
        $report = $this->panelReportWith([
            'total' => 12,
            'never_processed' => 4,
            'empty' => 0,
            'unreadable_format' => 0,
            'queue' => ['queued' => 1, 'claimed' => 0],
            'by_code' => [
                'error_vision_timeout' => 3,
                'skip_text_native' => 2,
                'skip_classifier_says_photo' => 1,
                'skip_produced_by_ocrflow' => 1,
            ],
            'by_engine' => [],
            'by_folder' => [],
            'read_by_engine' => [],
            'no_text_by_engine' => [],
            'produced_by_engine' => [],
        ]);

        $data = $this->controller(
            $this->user('alice'),
            $this->createMock(\OCA\OcrFlow\Storage\JobStore::class),
            $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class),
            null,
            $report,
        )->index()->getData();

        $this->assertSame(['attention' => 3, 'not_processed' => 5, 'processed' => 4], $data['summary']);
        $this->assertSame(
            $data['summary']['attention'] + $data['summary']['not_processed'] + $data['summary']['processed'],
            12,
        );
    }

    public function testAnEmptyReportStillHasAThreeNumberSummary(): void
    {
        $data = $this->controller(
            $this->user('alice'),
            $this->createMock(\OCA\OcrFlow\Storage\JobStore::class),
            $this->createMock(\OCA\OcrFlow\Storage\EnqueueService::class),
        )->index()->getData();

        $this->assertSame(['attention' => 0, 'not_processed' => 0, 'processed' => 0], $data['summary']);
    }
}
