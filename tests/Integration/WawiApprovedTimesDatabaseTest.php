<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Exports\AccountingClosureService;
use App\Domain\Exports\ApprovedTimeExportConfiguration;
use App\Domain\Exports\ApprovedTimeExportService;
use App\Domain\Timesheets\AdminBookingService;
use App\Domain\Timesheets\PausePolicyService;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Http\Controllers\ApprovedTimeFeedController;
use App\Http\Request;
use InvalidArgumentException;
use Tests\Support\MariaDbTestCase;

final class WawiApprovedTimesDatabaseTest extends MariaDbTestCase
{
    private const TOKEN = '1203456789012345678901234567890123456789012345678901234567890123';

    public function testOnlyExplicitAndNewFinalSnapshotsEnterOrderedFeedWithAuditedRevisions(): void
    {
        $worker = $this->createUser();
        $project = $this->createProject();
        $oldWork = $this->work($worker, $project, '2026-05-04');
        $this->work($worker, $project, '2026-05-05', 'sick');
        $newWork = $this->work($worker, $project, '2026-06-02');
        $this->work($worker, $project, '2026-07-02');

        $closures = new AccountingClosureService(
            $this->connection(),
            new AdminBookingService($this->connection(), new TimesheetCalculator())
        );
        $legacy = (int) $closures->createClosure(['type' => 'month', 'period' => '2026-05'], $worker)['closure']['id'];
        $export = $this->export();
        self::assertSame(['tenant' => 'test', 'source' => 'timeapp-test', 'events' => [], 'next_after' => 0],
            $export->feed(0, 100));

        self::assertSame(1, $export->releaseClosure($legacy, $worker));
        self::assertSame(0, $export->releaseClosure($legacy, $worker));
        $closures->setApprovedTimeExportService($export);
        $current = (int) $closures->createClosure(['type' => 'month', 'period' => '2026-06'], $worker)['closure']['id'];
        self::assertSame(1, count($export->closure($current, 0)['entries']));

        self::assertSame(2, $export->amend($legacy, $oldWork, 1, 'upsert', 450, 'Fixture correction', $worker));
        self::assertSame(2, $export->amend($legacy, $oldWork, 1, 'upsert', 450, 'Fixture correction', $worker));
        self::assertSame(3, $export->amend($legacy, $oldWork, 2, 'void', 0, 'Fixture cancellation', $worker));
        self::assertSame(4, $export->amend($legacy, $oldWork, 3, 'upsert', 455, 'Fixture restored', $worker));
        $this->expectRejected(fn () => $export->amend($legacy, $oldWork, 1, 'void', 0, 'Stale fixture action', $worker));

        $first = $export->feed(0, 1);
        self::assertSame('timesheet:' . $oldWork, $first['events'][0]['external_id']);
        $remaining = $export->feed($first['next_after'], 100);
        self::assertSame(
            ['timesheet:' . $newWork, 'timesheet:' . $oldWork, 'timesheet:' . $oldWork, 'timesheet:' . $oldWork],
            array_column($remaining['events'], 'external_id')
        );
        self::assertSame([1, 2, 3, 4], array_column($remaining['events'], 'revision'));
        self::assertSame(['upsert', 'upsert', 'void', 'upsert'], array_column($remaining['events'], 'operation'));
        self::assertSame([480, 450, 0, 455], array_column($remaining['events'], 'minutes'));
        foreach ([...$first['events'], ...$remaining['events']] as $event) {
            self::assertSame(['sequence', 'external_id', 'revision', 'operation', 'project_ref', 'worker_ref', 'work_date', 'minutes'],
                array_keys($event));
            self::assertSame('project:' . $project, $event['project_ref']);
            self::assertSame('user:' . $worker, $event['worker_ref']);
        }
        self::assertSame($remaining['next_after'], $export->feed($remaining['next_after'], 100)['next_after']);
        self::assertSame([], $this->export('other')->feed(0, 100)['events']);
        self::assertSame(480, (int) $this->connection()->fetchColumn(
            'SELECT net_minutes FROM accounting_closure_items WHERE timesheet_id = :timesheet',
            ['timesheet' => $oldWork]
        ));
        $audit = $this->connection()->fetchOne(
            'SELECT actor_user_id, reason FROM wawi_approved_time_events WHERE timesheet_id = :timesheet AND revision = 4',
            ['timesheet' => $oldWork]
        );
        self::assertSame($worker, (int) $audit['actor_user_id']);
        self::assertSame('Fixture restored', $audit['reason']);
    }

    public function testV2UsesFrozenPerBookingEvidenceAndNeverReconstructsADayOrLegacyCorrection(): void
    {
        $worker = $this->createUser();
        $first = $this->work($worker, $this->createProject(), '2026-07-02');
        $second = $this->work($worker, $this->createProject(), '2026-07-02');
        $openPause = $this->work($worker, $this->createProject(), '2026-07-03');
        $connection = $this->connection();
        $connection->execute("UPDATE timesheets SET start_time='06:22:00',end_time='08:00:00',
            gross_minutes=98,break_minutes=15,net_minutes=55 WHERE id=:id", ['id' => $first]);
        $connection->execute("UPDATE timesheets SET start_time='08:00:00',end_time='09:00:00',
            gross_minutes=60,break_minutes=30,net_minutes=30 WHERE id=:id", ['id' => $second]);

        $pauses = new TimesheetPauseService($connection, new PausePolicyService($connection));
        $pauses->addInterval($first, $worker, '2026-07-02 07:00:00', '2026-07-02 07:15:00', 'manual', null);
        $connection->execute('UPDATE timesheets SET break_minutes=0 WHERE id=:id', ['id' => $openPause]);
        $pauses->addInterval($openPause, $worker, '2026-07-03 08:00:00', null, 'manual', null);
        $closures = new AccountingClosureService($connection, new AdminBookingService($connection, new TimesheetCalculator()));
        $export = $this->export();
        $closures->setPauseService($pauses);
        $closures->setApprovedTimeExportService($export);
        $closure = $closures->createClosure(['type' => 'month', 'period' => '2026-07'], $worker)['closure'];

        $v1 = array_column($export->feed(0, 100)['events'], null, 'external_id');
        $v2 = $export->feed(0, 100, true);
        $events = array_column($v2['events'], null, 'external_id');
        $firstRef = 'timesheet:' . $first;
        $secondRef = 'timesheet:' . $second;
        self::assertCount(3, $events);
        self::assertArrayNotHasKey('work_evidence', $events['timesheet:' . $openPause]);
        self::assertSame(55, $v1[$firstRef]['minutes']);
        self::assertSame(30, $v1[$secondRef]['minutes']);
        self::assertArrayNotHasKey('work_evidence', $v1[$firstRef]);
        self::assertArrayNotHasKey('work_evidence', $events[$secondRef]);
        self::assertSame([
            'basis' => 'final_closure_pause_evidence',
            'actual_work_minutes' => 83,
            'accounted_work_minutes' => null,
        ], $events[$firstRef]['work_evidence']);
        self::assertSame(2, $export->amend((int) $closure['id'], $first, 1, 'upsert', 60, 'Explicit booked net correction', $worker));
        self::assertArrayNotHasKey('work_evidence', $export->feed($v2['next_after'], 100, true)['events'][0]);
        self::assertSame($events[$firstRef], $export->feed($events[$firstRef]['sequence'] - 1, 1, true)['events'][0]);
        self::assertSame($closure['snapshot_hash'], $connection->fetchColumn(
            'SELECT snapshot_hash FROM accounting_closures WHERE id=:id', ['id' => $closure['id']]
        ));
    }

    public function testReadRouteRejectsUnconfiguredTransportCredentialAndScope(): void
    {
        $export = $this->export();
        $controller = new ApprovedTimeFeedController($export);
        $headers = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
            'HTTP_X_PKWS_TENANT' => 'test',
            'HTTP_X_PKWS_SOURCE' => 'timeapp-test',
        ];
        $request = static fn (array $server, array $query = []): Request =>
            new Request('GET', ApprovedTimeFeedController::PATH, $query, [], [], [], $server);
        self::assertSame(404, (new ApprovedTimeFeedController(null))->index($request([]))->status());
        self::assertSame(403, $controller->index($request($headers + [
            'REMOTE_ADDR' => '192.0.2.7', 'HTTP_X_FORWARDED_PROTO' => 'https',
        ]))->status());
        self::assertSame(401, $controller->index($request([
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 64),
        ] + $headers))->status());
        self::assertSame(403, $controller->index($request([
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_PKWS_TENANT' => 'other',
        ] + $headers))->status());
        self::assertSame(422, $controller->index($request($headers + ['REMOTE_ADDR' => '127.0.0.1'], ['after' => ['1']]))->status());
        self::assertSame(422, $controller->index($request($headers + ['REMOTE_ADDR' => '127.0.0.1'], ['limit' => '101']))->status());
        $response = $controller->index($request($headers + ['REMOTE_ADDR' => '127.0.0.1']));
        self::assertSame(200, $response->status());
        self::assertSame('private, no-store', $response->headers()['Cache-Control']);
    }

    private function export(string $tenant = 'test'): ApprovedTimeExportService
    {
        $file = tempnam(sys_get_temp_dir(), 'timeapp-wawi-');
        self::assertIsString($file);
        try {
            file_put_contents($file, json_encode([
                'tenant' => $tenant,
                'source' => 'timeapp-test',
                'database' => $this->connectionConfig()['database'],
                'token_sha256' => hash('sha256', self::TOKEN),
                'allow_loopback_http' => true,
            ], JSON_THROW_ON_ERROR));
            $config = ApprovedTimeExportConfiguration::load($file, base_path('public'));
            self::assertInstanceOf(ApprovedTimeExportConfiguration::class, $config);

            return new ApprovedTimeExportService($this->connection(), $config);
        } finally {
            unlink($file);
        }
    }

    private function work(int $worker, int $project, string $date, string $type = 'work'): int
    {
        $times = $type === 'work'
            ? ['start' => '07:00:00', 'end' => '15:30:00', 'gross' => 510, 'break' => 30, 'net' => 480]
            : ['start' => null, 'end' => null, 'gross' => 0, 'break' => 0, 'net' => 0];
        $this->connection()->execute(
            "INSERT INTO timesheets (user_id, project_id, work_date, start_time, end_time, gross_minutes,
                break_minutes, net_minutes, entry_type, source, note, is_deleted, updated_at)
             VALUES (:worker, :project, :date, :start, :end, :gross, :break, :net, :type, 'app',
                'Synthetic bio detail not part of export', 0, NOW())",
            ['worker' => $worker, 'project' => $project, 'date' => $date, 'type' => $type] + $times
        );
        return $this->connection()->lastInsertId();
    }

    private function expectRejected(callable $callback): void
    {
        try {
            $callback();
            self::fail('A stale export revision was accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('inzwischen', $error->getMessage());
        }
    }
}
