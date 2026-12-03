<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Settings\CompanySettingsService;
use App\Domain\Timesheets\AdminBookingService;
use App\Domain\Timesheets\AppTimesheetSyncService;
use App\Domain\Timesheets\PausePolicyService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\Timesheets\TimesheetSignatureService;
use App\Domain\Timesheets\WorkdayStateCalculator;
use App\Domain\WorkTime\WorkTimePolicyService;
use App\Domain\WorkTime\WorkTimePreviewService;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tests\Support\MariaDbTestCase;

final class AutomaticPauseDatabaseTest extends MariaDbTestCase
{
    private function fixture(): array
    {
        $db = $this->connection();
        $id = $this->createUser();
        $day = new DateTimeImmutable('yesterday', new DateTimeZone('Europe/Berlin'));
        $date = $day->format('Y-m-d');
        $policies = new PausePolicyService($db);
        $version = $policies->createTemplate(['name' => 'Automatik', 'policy' => ['capture_mode' => 'automatic', 'minimum_over_six_minutes' => 45, 'minimum_over_nine_minutes' => 45]], $id)['version'];
        $assignment = $policies->assign(['user_id' => $id, 'policy_version_id' => $version['id'], 'effective_from' => $day->modify('+3 days')->format('Y-m-d'), 'reason' => 'Synthetischer Test'], $id);
        // Backdating is fixture-only. The production future gate remains unchanged.
        $db->execute('UPDATE employee_pause_policy_assignments SET effective_from = :day WHERE id = :id', ['day' => $date, 'id' => $assignment['id']]);
        $pauses = new TimesheetPauseService($db, $policies);
        $signatures = new TimesheetSignatureService($db, []);
        $sync = new AppTimesheetSyncService($db, new TimesheetCalculator(), new CompanySettingsService($db, []), new WorkdayStateCalculator(), $signatures);
        $sync->setPauseService($pauses);
        $admin = new AdminBookingService($db, new TimesheetCalculator(), $signatures);
        $admin->setPauseService($pauses);
        return [$id, $date, $sync, $pauses, $admin, $signatures];
    }

    public function testComingAndGoingDeductModelExactlyOnceAndKeepNoFictitiousBreaks(): void
    {
        [$id, $date, $sync, $pauses] = $this->fixture();
        $payload = ['action' => 'upsert', 'client_request_id' => 'automatic-work', 'work_date' => $date, 'start_time' => '08:00', 'end_time' => '16:00'];
        $result = $sync->sync($id, $payload);
        self::assertSame($result, $sync->sync($id, $payload));
        self::assertSame(45, $result['timesheet']['modelled_break_minutes']);
        self::assertSame(45, $result['timesheet']['break_minutes']);
        self::assertSame(435, $result['timesheet']['net_minutes']);
        self::assertSame([], $pauses->breaks($result['timesheet']['id']));
        self::assertSame('modelled', $result['break_assessment']['calculation_status']);
        self::assertSame(0, $result['break_assessment']['documented_break_minutes']);
        self::assertTrue($result['break_assessment']['pause_timing_unverified']);
        self::assertSame(435, $pauses->approvedWorkMinutesForEntries([$this->connection()->fetchOne('SELECT * FROM timesheets WHERE id = :id', ['id' => $result['timesheet']['id']])])[$result['timesheet']['id']]);
    }

    public function testProjectSessionsArchiveRestoreAndActualPauseDoNotMultiplyDeduction(): void
    {
        [$id, $date, $sync, $pauses, $admin] = $this->fixture();
        $sync->sync($id, ['action' => 'check_in', 'client_request_id' => 'first-in', 'work_date' => $date, 'start_time' => '08:00']);
        $first = $sync->sync($id, ['action' => 'check_out', 'client_request_id' => 'first-out', 'work_date' => $date, 'end_time' => '12:00'])['timesheet'];
        $secondIn = $sync->sync($id, ['action' => 'check_in', 'client_request_id' => 'second-in', 'work_date' => $date, 'start_time' => '12:00'])['timesheet'];
        $second = $sync->sync($id, ['action' => 'check_out', 'client_request_id' => 'second-out', 'work_date' => $date, 'end_time' => '16:00', 'expected_timesheet_id' => $secondIn['id']])['timesheet'];
        self::assertSame(45, (int) $this->connection()->fetchColumn('SELECT SUM(modelled_break_minutes) FROM timesheets WHERE is_deleted=0'));
        self::assertSame(435, (int) $this->connection()->fetchColumn('SELECT SUM(net_minutes) FROM timesheets WHERE is_deleted=0'));
        $admin->archive($first['id'], $id, 'Synthetische Korrektur');
        self::assertSame(0, (int) $admin->find($second['id'])['modelled_break_minutes']);
        $admin->restore($first['id'], $id, 'Synthetische Wiederherstellung');
        self::assertSame(45, (int) $this->connection()->fetchColumn('SELECT SUM(modelled_break_minutes) FROM timesheets WHERE is_deleted=0'));
        $sync->sync($id, ['action' => 'pause_record', 'client_request_id' => 'actual-pause', 'work_date' => $date, 'expected_timesheet_id' => $second['id'], 'break_started_at' => $date . 'T13:00', 'break_ended_at' => $date . 'T13:30']);
        self::assertSame(15, (int) $this->connection()->fetchColumn('SELECT SUM(modelled_break_minutes) FROM timesheets WHERE is_deleted=0'));
        self::assertSame(435, (int) $this->connection()->fetchColumn('SELECT SUM(net_minutes) FROM timesheets WHERE is_deleted=0'));
        self::assertSame(30, $pauses->assessmentForDay($id, $date)['documented_break_minutes']);
    }

    public function testCorePreviewSubtractsModelInsideOnlyAndAccountsUseStoredNet(): void
    {
        [$id, $date, $sync, $pauses, $admin] = $this->fixture();
        $policies = new WorkTimePolicyService($this->connection(), true);
        $version = $policies->createTemplate(['name' => 'Fenster', 'windows' => array_fill(1, 7, [['start' => '09:00', 'end' => '15:30']]), 'checkout_mode' => 'manual'], $id)['version'];
        $input = ['user_id' => $id, 'policy_version_id' => $version['id'], 'effective_from' => $date, 'reason' => 'Synthetischer Kernzeit-Test'];
        $input['preview_token'] = $policies->assignmentPreview($input, $id, 'test')['preview_token'];
        $policies->assign($input + ['confirm_impact' => '1'], $id, 'test');
        $result = $sync->sync($id, ['action' => 'upsert', 'client_request_id' => 'core-work', 'work_date' => $date, 'start_time' => '08:00', 'end_time' => '16:00']);
        $preview = new WorkTimePreviewService($this->connection(), $policies);
        $preview->setPauseService($pauses);
        $row = $preview->forUserPeriod($id, $date, $date)['rows'][0]['calculation'];
        self::assertSame(345, $row['inside_window_minutes']);
        self::assertSame(60, $row['outside_before_minutes']);
        self::assertSame(30, $row['outside_after_minutes']);
        self::assertSame(435, $row['actual_work_minutes']);
        self::assertSame(435, (int) $admin->find($result['timesheet']['id'])['net_minutes']);
    }

    public function testHarmlessAdminNotePreservesSignatureAndReopeningClearsModel(): void
    {
        [$id, $date, $sync, , $admin, $signatures] = $this->fixture();
        $entry = $sync->sync($id, ['action' => 'upsert', 'client_request_id' => 'signed-work', 'work_date' => $date, 'start_time' => '08:00', 'end_time' => '16:00'])['timesheet'];
        $db = $this->connection();
        $db->execute('INSERT INTO timesheet_customer_signatures (timesheet_id,user_id,customer_name,confirmation_text,signature_storage_path,signature_sha256,signed_at,created_by_user_id)
            VALUES (:id,:user,"Testkunde","Bestaetigt","protected/test.png",:hash,NOW(),:actor)', ['id' => $entry['id'], 'user' => $id, 'hash' => str_repeat('a',64), 'actor' => $id]);
        $admin->update($entry['id'], ['note' => 'Nur Notiz'], $id, 'Synthetische Notizkorrektur');
        self::assertNotNull($signatures->findActiveForTimesheet($entry['id']));
        $signatures->archiveActiveForTimesheet($entry['id'], $id);
        $admin->update($entry['id'], ['end_time' => ''], $id, 'Synthetisch wieder geoeffnet');
        self::assertSame(0, (int) $db->fetchColumn('SELECT modelled_break_minutes FROM timesheets WHERE id=:id', ['id' => $entry['id']]));
    }

    public function testProtectedEarlierBookingPreventsPartialDailyRedistribution(): void
    {
        [$id, $date, $sync] = $this->fixture();
        $sync->sync($id, ['action' => 'check_in', 'client_request_id' => 'protected-first-in', 'work_date' => $date, 'start_time' => '08:00']);
        $first = $sync->sync($id, ['action' => 'check_out', 'client_request_id' => 'protected-first-out', 'work_date' => $date, 'end_time' => '12:00'])['timesheet'];
        $db = $this->connection();
        $db->execute('INSERT INTO timesheet_customer_signatures (timesheet_id,user_id,customer_name,confirmation_text,signature_storage_path,signature_sha256,signed_at,created_by_user_id)
            VALUES (:id,:user,"Testkunde","Bestaetigt","protected/test.png",:hash,NOW(),:actor)', ['id' => $first['id'], 'user' => $id, 'hash' => str_repeat('b',64), 'actor' => $id]);
        $second = $sync->sync($id, ['action' => 'check_in', 'client_request_id' => 'protected-second-in', 'work_date' => $date, 'start_time' => '12:00'])['timesheet'];
        try {
            $sync->sync($id, ['action' => 'check_out', 'client_request_id' => 'protected-second-out', 'work_date' => $date, 'end_time' => '16:00', 'expected_timesheet_id' => $second['id']]);
            self::fail('A protected previous booking cannot be silently redistributed.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('bestaetigte Tagesbuchung', $exception->getMessage());
        }
        self::assertSame(0, (int) $db->fetchColumn('SELECT modelled_break_minutes FROM timesheets WHERE id=:id', ['id' => $first['id']]));
        self::assertNull($db->fetchColumn('SELECT end_time FROM timesheets WHERE id=:id', ['id' => $second['id']]));
    }

    public function testNightAllocationUsesDatedNextDayCoreWindow(): void
    {
        [$id, $date, $sync, $pauses] = $this->fixture();
        $next = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $policies = new WorkTimePolicyService($this->connection(), true);
        foreach ([[$date, $date, '09:00', '15:00'], [$next, '', '00:00', '06:00']] as [$from, $to, $start, $end]) {
            $version = $policies->createTemplate(['name' => 'Datierter Test ' . $from, 'windows' => array_fill(1, 7, [['start' => $start, 'end' => $end]]), 'checkout_mode' => 'manual'], $id)['version'];
            $input = ['user_id' => $id, 'policy_version_id' => $version['id'], 'effective_from' => $from, 'effective_to' => $to, 'reason' => 'Synthetischer datierter Fensterwechsel'];
            $input['preview_token'] = $policies->assignmentPreview($input, $id, 'night-test')['preview_token'];
            $policies->assign($input + ['confirm_impact' => '1'], $id, 'night-test');
        }
        $first = $sync->sync($id, ['action' => 'upsert', 'client_request_id' => 'outside-session', 'work_date' => $date, 'start_time' => '17:00', 'end_time' => '21:00'])['timesheet'];
        $nightIn = $sync->sync($id, ['action' => 'check_in', 'client_request_id' => 'night-in', 'work_date' => $date, 'start_time' => '22:00'])['timesheet'];
        $night = $sync->sync($id, ['action' => 'check_out', 'client_request_id' => 'night-out', 'work_date' => $date, 'end_time' => '06:00', 'expected_timesheet_id' => $nightIn['id']])['timesheet'];
        self::assertSame(0, (int) $this->connection()->fetchColumn('SELECT modelled_break_minutes FROM timesheets WHERE id=:id', ['id' => $first['id']]));
        self::assertSame(45, $night['modelled_break_minutes']);
        $preview = new WorkTimePreviewService($this->connection(), $policies);
        $preview->setPauseService($pauses);
        self::assertSame(315, $preview->forTimesheet($this->connection()->fetchOne('SELECT * FROM timesheets WHERE id=:id', ['id' => $night['id']]))['calculation']['inside_window_minutes']);
    }
}
