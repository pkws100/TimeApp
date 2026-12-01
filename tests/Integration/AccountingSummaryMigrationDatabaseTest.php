<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\Exports\AccountingClosureService;
use App\Domain\Exports\AccountingEmployeeSummaryService;
use App\Domain\TimeAccounts\DailyTargetService;
use App\Domain\TimeAccounts\TimeAccountService;
use App\Domain\Timesheets\AdminBookingService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Domain\WorkTime\WorkTimePolicyService;
use App\Domain\WorkTime\WorkTimePreviewService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MariaDbScratchConfig;
use Tests\Support\MariaDbTestCase;

final class AccountingSummaryMigrationDatabaseTest extends MariaDbTestCase
{
    // Test the accounting summary rollback guard before later forward-only migrations.
    protected const INITIAL_MIGRATION_TARGET = '20261127120000';

    #[DataProvider('rollbackEvidenceCases')]
    public function testMigrationRollbackRefusesToRemoveStoredSummaryEvidence(bool $withEvidence): void
    {
        $connection = $this->connection();
        $userId = $this->createUser();
        $projectId = $this->createProject();
        $connection->execute(
            'INSERT INTO timesheets (user_id, project_id, work_date, start_time, end_time,
                gross_minutes, break_minutes, net_minutes, entry_type, source)
             VALUES (:user, :project, "2025-05-08", "08:00", "09:00", 60, 0, 60, "work", "admin")',
            ['user' => $userId, 'project' => $projectId]
        );
        $calendar = new CalendarPolicyService($connection);
        $policies = new WorkTimePolicyService($connection);
        $closures = new AccountingClosureService($connection, new AdminBookingService($connection, new TimesheetCalculator()));
        $closures->setEmployeeSummaryService(new AccountingEmployeeSummaryService(
            $connection,
            new TimeAccountService($connection, $calendar),
            new DailyTargetService($calendar),
            $policies,
            new WorkTimePreviewService($connection, $policies)
        ));
        $final = $closures->createClosure(['period' => '2025-05'], $userId);
        self::assertSame([$userId], array_column($final['employee_summaries'], 'user_id'));
        $closureKey = ['id' => (int) $final['closure']['id']];
        $summaryQuery = 'SELECT document_summary_json FROM accounting_closures WHERE id = :id';
        $storedSummary = $connection->fetchColumn($summaryQuery, $closureKey);
        self::assertIsString($storedSummary);
        self::assertNotEmpty($storedSummary);
        if (!$withEvidence) {
            $connection->execute('UPDATE accounting_closures SET document_summary_json = NULL WHERE id = :id', $closureKey);
        }

        $configuration = tempnam(sys_get_temp_dir(), 'timeapp-summary-migration-');
        self::assertNotFalse($configuration);
        try {
            $config = [
                'paths' => ['migrations' => base_path('migrations')],
                'environments' => [
                    'default_migration_table' => 'phinxlog',
                    'default_environment' => 'test',
                    'test' => MariaDbScratchConfig::phinxEnvironment((string) $this->connectionConfig()['database']),
                ],
                'version_order' => 'creation',
            ];
            self::assertNotFalse(file_put_contents($configuration, '<?php return ' . var_export($config, true) . ';'));
            $process = proc_open(
                [PHP_BINARY, base_path('vendor/bin/phinx'), 'rollback', '-c', $configuration, '-e', 'test', '-t', '20261126120000'],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                base_path()
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertNotSame(0, proc_close($process));
            self::assertStringContainsString('Festgeschriebene Abrechnungsnachweise', $output);
            self::assertTrue($connection->columnExists('accounting_closures', 'document_summary_json'));
            self::assertSame(self::INITIAL_MIGRATION_TARGET, (string) $connection->fetchColumn('SELECT MAX(version) FROM phinxlog'));
            self::assertSame($withEvidence ? $storedSummary : null, $connection->fetchColumn($summaryQuery, $closureKey));
        } finally {
            unlink($configuration);
        }
    }

    public static function rollbackEvidenceCases(): iterable
    {
        yield 'stored evidence' => [true];
        yield 'empty additive column still protects earlier boundary' => [false];
    }
}
