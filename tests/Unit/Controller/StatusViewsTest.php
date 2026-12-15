<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Controller;

use OCA\OcrFlow\Controller\StatusController;
use OCA\OcrFlow\Report\PanelReport;
use OCA\OcrFlow\Service\AccessGate;
use OCA\OcrFlow\Service\EnginePolicy;
use OCA\OcrFlow\Tests\Unit\Storage\StoreJournal;
use OCA\OcrFlow\Service\SpendPolicy;
use OCA\OcrFlow\Storage\EnqueueService;
use OCA\OcrFlow\Storage\JobStore;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * A view is a partition: every file appears exactly once, in every grouping.
 *
 * The defect these pin: the old report let a file fall out of a grouping (a
 * queued file had no code, so source and folder views dropped it), and it
 * split one reader into two rows when its runtime version changed. A count
 * that does not add up is worse than no count.
 */
class StatusViewsTest extends TestCase
{
    private function report(): array
    {
        return [
            'total' => 12,
            'never_processed' => 4,
            'empty' => 0,
            'unreadable_format' => 0,
            'queue' => ['queued' => 2, 'claimed' => 0],
            'by_code' => [
                'error_vision_timeout' => 1,
                'skip_produced_by_ocrflow' => 1,
                'skip_text_native' => 1,
                'skip_classifier_says_photo' => 1,
                '' => 2,
            ],
            'by_engine' => [
                ['engine' => 'google', 'engine_model' => 'gemini-2.5-flash', 'engine_runtime_version' => '1.0.0', 'code' => '', 'count' => 1],
                ['engine' => 'google', 'engine_model' => 'gemini-2.5-flash', 'engine_runtime_version' => '1.1.0', 'code' => 'skip_produced_by_ocrflow', 'count' => 1],
                ['engine' => 'tesseract', 'engine_model' => null, 'engine_runtime_version' => '5.4.0', 'code' => '', 'count' => 3],
                ['engine' => null, 'engine_model' => null, 'engine_runtime_version' => null, 'code' => '', 'count' => 1],
            ],
            'by_folder' => [
                ['folder' => 'Work', 'code' => '', 'count' => 2],
                ['folder' => '(root)', 'code' => 'error_vision_timeout', 'count' => 1],
                ['folder' => 'Work/Scans', 'code' => 'skip_text_native', 'count' => 1],
                ['folder' => 'Work', 'code' => '', 'count' => 2],
            ],
            'read_by_engine' => [],
            'no_text_by_engine' => [],
            'produced_by_engine' => [],
        ];
    }

    private function viewsFor(array $report, string $scope = 'all', ?IRequest $request = null): array
    {
        if ($request === null) {
            $request = $this->createMock(IRequest::class);
            $request->method('getParam')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $key === 'scope' ? $scope : $default,
            );
        }
        $panel = $this->createMock(PanelReport::class);
        $panel->method('forUser')->willReturn($report);
        $panel->method('pageStatsFor')->willReturn(['avg_pages' => null, 'samples' => 0, 'per_minute' => null]);

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('tesseract');
        $config->method('getUserValue')->willReturn('0');

        $session = $this->createMock(IUserSession::class);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('alice');
        $session->method('getUser')->willReturn($user);

        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isInGroup')->willReturn(true);

        $controller = new StatusController(
            'ocrflow',
            $request,
            $this->createMock(JobStore::class),
            $this->createMock(EnqueueService::class),
            $this->createMock(IJobList::class),
            $session,
            new AccessGate($config, $groups),
            new EnginePolicy($config),
            $panel,
            new StoreJournal($this->createMock(IDBConnection::class), 2000),
            new SpendPolicy(null),
        );

        return $controller->index()->getData()['views'];
    }

    private function sumTop(array $rows): int
    {
        return array_sum(array_map(static fn (array $row): int => (int) ($row['count'] ?? 0), $rows));
    }

    private function sumWhere(array $rows, string $id): int
    {
        $total = 0;
        foreach ($rows as $row) {
            if (($row['id'] ?? null) === $id) {
                $total += (int) ($row['count'] ?? 0);
            }
            foreach (($row['children'] ?? []) as $child) {
                if (($child['id'] ?? null) === $id) {
                    $total += (int) ($child['count'] ?? 0);
                }
            }
        }
        return $total;
    }

    public function testEveryViewPartitionsTheTotal(): void
    {
        $views = $this->viewsFor($this->report());

        foreach (['outcome', 'how', 'source', 'folder', 'engine'] as $name) {
            $this->assertArrayHasKey($name, $views);
            $this->assertSame(12, $this->sumTop($views[$name]), $name . ' must count every file once');
        }
    }

    public function testEngineChildrenSumToTheirParent(): void
    {
        $views = $this->viewsFor($this->report());

        foreach ($views['engine'] as $row) {
            $this->assertSame(
                (int) $row['count'],
                array_sum(array_map(static fn (array $child): int => (int) $child['count'], $row['children'] ?? [])),
                'engine row ' . $row['id'],
            );
        }
    }

    public function testOneReaderWithTwoVersionsIsOneRow(): void
    {
        $views = $this->viewsFor($this->report());

        $google = array_values(array_filter(
            $views['engine'],
            static fn (array $row): bool => str_contains((string) $row['label'], 'Google'),
        ));

        $this->assertCount(1, $google, 'a runtime upgrade must not split the reader');
        $this->assertSame(2, (int) $google[0]['count']);
    }

    public function testSourceDoesNotInventAPdf(): void
    {
        $report = $this->report();
        $report['total'] = 1;
        $report['never_processed'] = 0;
        $report['queue'] = ['queued' => 0, 'claimed' => 0];
        $report['by_code'] = ['skip_produced_by_ocrflow' => 1];
        $report['by_engine'] = [
            ['engine' => 'tesseract', 'engine_model' => null, 'engine_runtime_version' => '5.4.0', 'code' => 'skip_produced_by_ocrflow', 'count' => 1],
        ];
        $report['by_folder'] = [['folder' => '(root)', 'code' => 'skip_produced_by_ocrflow', 'count' => 1]];
        $views = $this->viewsFor($report);

        $pdf = array_values(array_filter(
            $views['source'],
            static fn (array $row): bool => $row['id'] === 'pdf',
        ));

        // The produced row is an image turned into a PDF by us. Its source
        // file is still an image; counting it as PDF would invent a scan.
        $this->assertSame(0, $pdf === [] ? 0 : (int) $pdf[0]['count']);
        $this->assertSame(1, $this->sumWhere($views['source'], 'image'));
    }

    public function testFolderViewShowsTheFolder(): void
    {
        $views = $this->viewsFor($this->report());

        $folders = array_column($views['folder'], 'label');

        $this->assertContains('Work', $folders);
        $this->assertContains('Work/Scans', $folders);
        $this->assertContains('(root)', $folders);
    }

    public function testWaitingFilesAppearInEveryGrouping(): void
    {
        $views = $this->viewsFor($this->report());

        // Six files are waiting: four never processed, two in the queue.
        $this->assertSame(4, $this->sumWhere($views['outcome'], 'not_processed'));
        $this->assertSame(6, $this->sumWhere($views['source'], 'not_processed'));
        $this->assertSame(6, $this->sumWhere($views['folder'], 'not_processed'));
        $this->assertSame(6, $this->sumWhere($views['engine'], 'not_processed'));
    }

    public function testProcessedScopeExcludesErrorsAndWaiting(): void
    {
        // The Processed card answers "what did the app finish with": only the
        // five successful states, none of the problems, none of the waiting.
        $views = $this->viewsFor($this->report(), 'processed');

        $outcomeIds = array_column($views['outcome'], 'id');
        $this->assertNotContains('error', $outcomeIds);
        $this->assertNotContains('not_processed', $outcomeIds);
        $this->assertNotContains('queue', $outcomeIds);
        // This fixture: read 2 + produced 1 + born_digital 1 + image 1 = 5.
        $this->assertSame(5, $this->sumTop($views['outcome']));

        $sourceIds = array_column($views['source'], 'id');
        $this->assertNotContains('unknown', $sourceIds);
        $this->assertNotContains('not_processed', $sourceIds);

        $this->assertNotContains(
            'not_processed',
            array_column($views['folder'], 'id'),
            'waiting files never appear in the processed scope',
        );
        $this->assertNotContains(
            'waiting',
            array_column($views['engine'], 'id'),
            'waiting files never appear in the processed scope',
        );
    }

    public function testAttentionScopeHasOnlyProblemsAndWaiting(): void
    {
        $views = $this->viewsFor($this->report(), 'attention');

        $outcomeIds = array_column($views['outcome'], 'id');
        foreach ($outcomeIds as $id) {
            $this->assertContains($id, ['not_processed', 'queue', 'error']);
        }
        // never 4 + queue 2 + error 1 = 7.
        $this->assertSame(7, $this->sumTop($views['outcome']));
    }

    public function testScopesPartitionTheLiveTotal(): void
    {
        $total = 12;
        $processed = $this->sumTop($this->viewsFor($this->report(), 'processed')['outcome']);
        $attention = $this->sumTop($this->viewsFor($this->report(), 'attention')['outcome']);

        $this->assertSame($total, $processed + $attention);
    }

    public function testControllerReadsTheScopeFromTheRequest(): void
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'scope' ? 'processed' : $default,
        );

        $views = $this->viewsFor($this->report(), request: $request);

        $this->assertNotContains('error', array_column($views['outcome'], 'id'));
    }

    public function testAnUnknownScopeFallsBackToAll(): void
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'scope' ? 'bogus' : $default,
        );

        $views = $this->viewsFor($this->report(), request: $request);

        // The 'all' view still carries the waiting row in every grouping.
        $this->assertSame(6, $this->sumWhere($views['source'], 'not_processed'));
    }
}
