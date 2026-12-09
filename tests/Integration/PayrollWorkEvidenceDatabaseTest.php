<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Auth\AuthService;
use App\Domain\Exports\PayrollDocumentExportService;
use App\Domain\Payroll\PayrollBasisService;
use App\Domain\Payroll\PayrollWorkflowService;
use App\Domain\Settings\CompanySettingsService;
use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Domain\Timesheets\AppTimesheetSyncService;
use App\Domain\Timesheets\PausePolicyService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\Timesheets\TimesheetWriteGuard;
use App\Domain\Timesheets\WorkdayStateCalculator;
use App\Domain\Users\PermissionMatrix;
use App\Domain\WorkTime\WorkTimeDeviationService;
use App\Domain\WorkTime\WorkTimePolicyService;
use App\Domain\WorkTime\WorkTimePreviewService;
use App\Http\Controllers\AdminPayrollExportController;
use App\Http\Request;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tests\Support\MariaDbTestCase;

final class PayrollWorkEvidenceDatabaseTest extends MariaDbTestCase
{
    private const DAY = '2025-06-30';
    private const MONTH = '2025-06';

    public function testWindowEvidenceGatesSettlementWithoutReplacingThePostedWorkBalance(): void
    {
        $employee = $this->employee(0.5);
        $actor = $this->createUser();
        $db = $this->connection();
        $policies = $this->assignWorkWindow($employee, $actor);
        $entry = $this->recordHour($employee, $this->createProject(), self::DAY, '07:50', '08:50');
        $command = [
            'intent' => 'prepare', 'decision' => 'payout', 'minutes' => 15,
            'request_id' => 'test-window-payout', 'reason' => 'Genehmigte Arbeit prüfen',
        ];

        $disabled = $this->workflow(false)->preview($employee, self::MONTH, $command, $actor, 'test-payroll');
        self::assertFalse($disabled['basis']['work_time']['enabled']);
        self::assertSame(60, $disabled['basis']['actual_minutes']);
        self::assertSame(30, $disabled['month_before_minutes']);
        self::assertNotEmpty($disabled['preview_token']);

        $pending = $this->workflow(true)->preview($employee, self::MONTH, $command, $actor, 'test-payroll');
        self::assertTrue($pending['basis']['work_time']['preview_only']);
        self::assertSame(10, $pending['basis']['work_time']['outside_pending_minutes']);
        self::assertSame(50, $pending['basis']['work_time']['accountable_work_minutes']);
        self::assertSame(60, $pending['basis']['actual_minutes']);
        self::assertSame(30, $pending['month_before_minutes']);
        self::assertSame('', $pending['preview_token']);
        self::assertSame([$entry], array_column($pending['basis']['blockers'], 'timesheet_id'));
        self::assertSame(['work_time_unresolved'], array_column($pending['basis']['blockers'], 'code'));

        $preview = new WorkTimePreviewService($db, $policies);
        self::assertSame(1, $preview->reconcileUser($employee, self::DAY, self::DAY)['created']);
        $deviation = (int) $db->fetchColumn('SELECT id FROM work_time_deviations WHERE timesheet_id = :entry', ['entry' => $entry]);
        $decisions = new WorkTimeDeviationService($db, $policies);
        $decisions->decide($deviation, 'approved', $actor, 'Angeordnete Arbeit belegt', 'test-payroll-approved');
        $approved = $this->workflow(true)->preview($employee, self::MONTH, $command, $actor, 'test-payroll');
        self::assertSame([], $approved['basis']['blockers']);
        self::assertSame(10, $approved['basis']['work_time']['outside_approved_minutes']);
        self::assertSame(60, $approved['basis']['work_time']['accountable_work_minutes']);
        self::assertSame(30, $approved['month_before_minutes']);
        self::assertSame(15, $approved['month_after_minutes']);
        self::assertNotEmpty($approved['preview_token']);
        self::assertNotSame($pending['basis']['source_hash'], $approved['basis']['source_hash']);

        $decisions->decide($deviation, 'rejected', $actor, 'Außenzeit abgelehnt', 'test-payroll-rejected');
        $rejected = $this->workflow(true)->preview($employee, self::MONTH, $command, $actor, 'test-payroll');
        self::assertSame(['work_time_rejected'], array_column($rejected['basis']['blockers'], 'code'));
        self::assertSame('', $rejected['preview_token']);
        self::assertSame(60, (int) $db->fetchColumn('SELECT net_minutes FROM timesheets WHERE id = :id', ['id' => $entry]));
        self::assertSame(0, (int) $db->fetchColumn('SELECT COUNT(*) FROM time_account_entries WHERE user_id = :id', ['id' => $employee]));
    }

    public function testPriorWindowEvidenceBlocksPreparingConfirmingAndExportingTheCurrentPosition(): void
    {
        $employee = $this->employee(0.5);
        $actor = $this->createUser();
        $db = $this->connection();
        $policies = $this->assignWorkWindow($employee, $actor);
        $project = $this->createProject();
        $priorEntry = $this->recordHour($employee, $project, self::DAY, '07:50', '08:50');
        $month = '2025-07';
        foreach (['2025-07-07', '2025-07-14', '2025-07-21', '2025-07-28'] as $date) {
            $this->recordHour($employee, $project, $date, '08:00', '09:00');
        }
        $now = new DateTimeImmutable('2025-08-01T00:01:00+02:00');
        $basis = new PayrollBasisService($db, true);
        $monthly = $basis->month($employee, $month, $now);
        self::assertSame([], $monthly['blockers']);
        self::assertSame(120, $monthly['monthly_balance_minutes']);
        self::assertSame(150, $monthly['cumulative_balance_minutes']);
        $workflow = $this->workflow(true, $now);
        $secret = 'test-payroll';
        $prepare = [
            'intent' => 'prepare', 'decision' => 'payout', 'minutes' => 15, 'eligibility_confirmed' => true,
            'request_id' => 'test-prior-window-payout', 'reason' => 'Genehmigte Arbeit prüfen',
        ];
        $pending = $workflow->preview($employee, $month, $prepare, $actor, $secret);
        self::assertSame('', $pending['preview_token']);
        self::assertSame(['work_time_unresolved'], array_column($pending['basis']['blockers'], 'code'));
        self::assertSame([true], array_column($pending['basis']['blockers'], 'in_carry'));
        self::assertSame([self::DAY], array_column($pending['basis']['blockers'], 'date'));
        self::assertSame([$priorEntry], array_column($pending['basis']['blockers'], 'timesheet_id'));

        self::assertSame(1, (new WorkTimePreviewService($db, $policies))->reconcileUser($employee, self::DAY, self::DAY)['created']);
        $deviation = (int) $db->fetchColumn('SELECT id FROM work_time_deviations WHERE timesheet_id = :entry', ['entry' => $priorEntry]);
        $decisions = new WorkTimeDeviationService($db, $policies);
        $decisions->decide($deviation, 'approved', $actor, 'Angeordnete Arbeit belegt', 'test-prior-payroll-approved');
        $eligible = $workflow->preview($employee, $month, $prepare, $actor, $secret);
        self::assertSame([], $eligible['errors']);
        self::assertSame($monthly['source_hash'], $eligible['source_hash']);
        $prepared = $workflow->commit($employee, $month, $prepare, $actor, $secret, $eligible['preview_token']);
        $confirm = [
            'intent' => 'confirm', 'revision_id' => $prepared['id'], 'confirmed' => true,
            'reason' => 'Prüfung der Stundenabrechnung', 'external_reference' => 'Externer Testbeleg', 'request_id' => 'test-prior-window-confirm',
        ];
        $before = $workflow->preview($employee, $month, $confirm, $actor, $secret);
        self::assertNotEmpty($before['preview_token']);

        $exports = new AdminPayrollExportController($workflow, $basis, new PayrollDocumentExportService(), $this->payrollExportAuth($actor), true);
        $request = new Request('GET', '/admin/accounting/payroll/users/' . $employee . '/export', [
            'month' => $month, 'revision_id' => $prepared['id'], 'format' => 'csv',
        ], [], [], [], []);
        self::assertSame(200, $exports->download($request, ['id' => $employee])->status());

        $decisions->decide($deviation, 'rejected', $actor, 'Außenzeit abgelehnt', 'test-prior-payroll-rejected');
        $after = $workflow->preview($employee, $month, $confirm, $actor, $secret);
        self::assertSame(['work_time_rejected'], array_column($after['basis']['blockers'], 'code'));
        self::assertSame($prepared['source_hash'], $after['source_hash']);
        self::assertSame('', $after['preview_token']);
        self::assertSame(409, $exports->download($request, ['id' => $employee])->status());
        try {
            $workflow->commit($employee, $month, $confirm, $actor, $secret, $before['preview_token']);
            self::fail('Ein ungeklärter Vortrag darf keine finanzielle Bestätigung erzeugen.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('30.06.2025', $exception->getMessage());
        }
        self::assertSame([$prepared['id']], array_column($workflow->revisions($employee, $month), 'id'));
        self::assertSame(0, (int) $db->fetchColumn('SELECT COUNT(*) FROM time_account_entries WHERE user_id = :id', ['id' => $employee]));
    }

    public function testAutomaticDeductionAndManualPauseEvidenceReachTheSameNetPayrollBasis(): void
    {
        $automatic = $this->employee(8);
        $manual = $this->employee(8);
        $db = $this->connection();
        $pauses = new TimesheetPauseService($db, new PausePolicyService($db));
        $sync = new AppTimesheetSyncService($db, new TimesheetCalculator(), new CompanySettingsService($db, []), new WorkdayStateCalculator());
        $sync->setPauseService($pauses);
        $this->assignPauseModel($automatic, 'automatic');
        $this->assignPauseModel($manual, 'manual');
        $stamp = ['action' => 'upsert', 'work_date' => self::DAY, 'start_time' => '08:00', 'end_time' => '16:00'];
        $autoEntry = $sync->sync($automatic, $stamp + ['client_request_id' => 'payroll-automatic-pause-work'])['timesheet'];
        $manualEntry = $sync->sync($manual, $stamp + ['client_request_id' => 'payroll-manual-pause-work'])['timesheet'];

        $basis = new PayrollBasisService($db, true);
        $auto = $basis->month($automatic, self::MONTH, $this->asOf());
        self::assertSame(45, $autoEntry['modelled_break_minutes']);
        self::assertSame([], $pauses->breaks($autoEntry['id']));
        self::assertSame([], $auto['blockers']);
        self::assertSame(435, $auto['actual_minutes']);
        self::assertSame(-45, $auto['monthly_balance_minutes']);

        $missing = $basis->month($manual, self::MONTH, $this->asOf());
        self::assertSame(480, $missing['actual_minutes']);
        self::assertSame(['pause_unresolved'], array_column($missing['blockers'], 'code'));
        self::assertSame([self::DAY], array_column($missing['blockers'], 'date'));
        $recorded = $sync->sync($manual, [
            'action' => 'pause_record', 'client_request_id' => 'payroll-evidenced-pause', 'work_date' => self::DAY,
            'expected_timesheet_id' => $manualEntry['id'], 'break_started_at' => self::DAY . 'T12:00', 'break_ended_at' => self::DAY . 'T12:45',
        ]);
        self::assertSame(45, $recorded['break_assessment']['documented_break_minutes']);
        self::assertSame(0, $recorded['timesheet']['modelled_break_minutes']);
        $resolved = $basis->month($manual, self::MONTH, $this->asOf());
        self::assertSame([], $resolved['blockers']);
        self::assertSame($auto['actual_minutes'], $resolved['actual_minutes']);
        self::assertSame($auto['monthly_balance_minutes'], $resolved['monthly_balance_minutes']);
        self::assertNotSame($missing['source_hash'], $resolved['source_hash']);
    }

    private function employee(float $weeklyHours): int
    {
        $id = $this->createUser(['target_hours_mode' => 'week', 'target_hours_week' => $weeklyHours, 'workdays_mask' => '1']);
        $this->connection()->execute('UPDATE users SET employment_start_date = :day WHERE id = :id', ['day' => self::DAY, 'id' => $id]);
        $journal = new AccountJournalService($this->connection());
        (new EmployeeAccountCutoverService($this->connection(), $journal))->finalize(['user_id' => $id, 'effective_from' => self::DAY], $id);

        return $id;
    }

    private function assignWorkWindow(int $employee, int $actor): WorkTimePolicyService
    {
        $policies = new WorkTimePolicyService($this->connection(), true);
        $template = $policies->createTemplate([
            'name' => 'Kernzeit am letzten Solltag',
            'policy' => ['windows' => [1 => [['start' => '08:00', 'end' => '16:00']]]],
        ], $actor);
        $assignment = [
            'user_id' => $employee, 'policy_version_id' => $template['version']['id'],
            'effective_from' => self::DAY, 'effective_to' => self::DAY, 'reason' => 'Synthetische datierte Mitarbeiterzuordnung',
        ];
        $assignment['preview_token'] = $policies->assignmentPreview($assignment, $actor, 'test-assignment')['preview_token'];
        $policies->assign($assignment + ['confirm_impact' => '1'], $actor, 'test-assignment');

        return $policies;
    }

    private function recordHour(int $employee, int $project, string $date, string $start, string $end): int
    {
        $db = $this->connection();
        $db->execute(
            'INSERT INTO timesheets (user_id,project_id,work_date,start_time,end_time,gross_minutes,break_minutes,net_minutes,entry_type,source)
             VALUES (:user,:project,:work_date,:start_time,:end_time,60,0,60,"work","admin")',
            ['user' => $employee, 'project' => $project, 'work_date' => $date, 'start_time' => $start, 'end_time' => $end],
        );

        return $db->lastInsertId();
    }

    private function payrollExportAuth(int $actor): AuthService
    {
        $db = $this->connection();
        $db->execute('INSERT INTO roles (slug, name, is_system_role) VALUES ("payroll-export-test", "Lohnexport", 0)');
        $role = $db->lastInsertId();
        $db->execute('INSERT INTO user_roles (user_id, role_id) VALUES (:user, :role)', ['user' => $actor, 'role' => $role]);
        foreach (['payroll.view', 'time_accounts.view', 'reports.accounting.export'] as $permission) {
            $db->execute('INSERT INTO permissions (code, label, scope) VALUES (:code, :label, "accounting")', ['code' => $permission, 'label' => $permission]);
            $db->execute('INSERT INTO role_permissions (role_id, permission_id) VALUES (:role, :permission)', ['role' => $role, 'permission' => $db->lastInsertId()]);
        }
        $_SESSION['auth']['user_id'] = $actor;

        return new AuthService($db, new PermissionMatrix([], []));
    }

    private function assignPauseModel(int $employee, string $captureMode): void
    {
        $policies = new PausePolicyService($this->connection());
        $version = $policies->createTemplate([
            'name' => 'Pausennachweis ' . $captureMode,
            'policy' => ['capture_mode' => $captureMode, 'minimum_over_six_minutes' => 45, 'minimum_over_nine_minutes' => 45],
        ], $employee)['version'];
        $assignment = $policies->assign([
            'user_id' => $employee, 'policy_version_id' => $version['id'],
            'effective_from' => (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Berlin')))->format('Y-m-d'),
            'reason' => 'Synthetische datierte Pausenregel',
        ], $employee);
        $this->connection()->execute('UPDATE employee_pause_policy_assignments SET effective_from = :day WHERE id = :id', [
            'day' => self::DAY, 'id' => $assignment['id'],
        ]);
    }

    private function workflow(bool $windowsEnabled, ?DateTimeImmutable $now = null): PayrollWorkflowService
    {
        $db = $this->connection();
        $journal = new AccountJournalService($db);
        $guard = new TimesheetWriteGuard($db);
        return new PayrollWorkflowService(
            $db, new PayrollBasisService($db, $windowsEnabled), new EmployeeAccountCutoverService($db, $journal, $guard),
            $journal, $guard, $now ?? $this->asOf(),
        );
    }

    private function asOf(): DateTimeImmutable
    {
        return new DateTimeImmutable('2025-07-01T00:01:00+02:00');
    }
}
