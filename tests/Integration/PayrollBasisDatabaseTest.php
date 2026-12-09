<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\Payroll\PayrollBasisService;
use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Domain\TimeAccounts\TimeAccountService;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MariaDbTestCase;

final class PayrollBasisDatabaseTest extends MariaDbTestCase
{
    #[DataProvider('monthExamples')]
    public function testRealWorkCreditsAndCarryProduceSeparateBalances(
        int $workHours,
        string $absenceType,
        int $absenceDays,
        int $openingHours,
        int $expectedHours
    ): void {
        $employee = $this->weeklyEmployee();
        $this->cutover($employee, $openingHours * 60);
        $workDates = [];
        for ($day = 1; $day <= 30; ++$day) {
            $date = new DateTimeImmutable(sprintf('2025-06-%02d', $day));
            if ((int) $date->format('N') <= 5) {
                $workDates[] = $date->format('Y-m-d');
            }
        }
        foreach (array_splice($workDates, 0, $absenceDays) as $date) {
            $this->absence($employee, $date, $absenceType, $absenceType . '_paid', 480);
        }
        $totalMinutes = $workHours * 60;
        $perDay = intdiv($totalMinutes, count($workDates));
        $remainder = $totalMinutes % count($workDates);
        foreach ($workDates as $index => $date) {
            $this->work($employee, $date, $perDay + ($index < $remainder ? 1 : 0));
        }

        $basis = $this->basis()->month($employee, '2025-06', $this->inJuly());
        self::assertSame([], $basis['blockers']);
        self::assertSame(10080, $basis['contract_minutes']);
        self::assertSame(10080, $basis['effective_minutes']);
        self::assertSame($totalMinutes, $basis['actual_minutes']);
        self::assertSame($absenceDays * 480, $basis['credited_minutes']);
        self::assertSame($totalMinutes + $absenceDays * 480, $basis['accounted_minutes']);
        self::assertSame($absenceDays, $basis['absence_categories']['paid_' . $absenceType]['days']);
        self::assertSame($expectedHours * 60, $basis['raw_delta_minutes']);
        self::assertSame($expectedHours * 60, $basis['monthly_balance_minutes']);
        self::assertSame($openingHours * 60, $basis['prior_balance_minutes']);
        self::assertSame(($openingHours + $expectedHours) * 60, $basis['cumulative_balance_minutes']);
        self::assertSame([], $basis['journal_entries']);
        self::assertSame([], $basis['closures']);
        if ($absenceType === 'vacation' && $absenceDays > 0) {
            $vacation = (new TimeAccountService($this->connection(), new CalendarPolicyService($this->connection())))
                ->vacationYearAsOf($employee, 2025, '2025-06-30');
            self::assertSame(30.0, $vacation['opening_balance_days']);
            self::assertSame(5.0, $vacation['approved_taken_past_days']);
            self::assertSame(25.0, $vacation['remaining_at_date_days']);
        }
    }

    public static function monthExamples(): iterable
    {
        yield 'two sick days compensate 16 hours' => [152, 'sick', 2, 20, 0];
        yield 'five vacation days compensate 40 hours' => [128, 'vacation', 5, 0, 0];
        yield 'sickness leaves two hours deficit' => [150, 'sick', 2, 0, -2];
        yield 'no absence credit leaves 18 hours deficit' => [150, 'sick', 0, -5, -18];
        yield 'surplus remains distinct from prior debt' => [180, 'vacation', 0, -20, 12];
        yield 'prior surplus remains separate from monthly deficit' => [150, 'sick', 0, 20, -18];
    }

    public function testIndividualDaysAndCalendarDoNotMultiplyLegacyCredits(): void
    {
        $employee = $this->createUser(['target_hours_mode' => 'week', 'target_hours_week' => 24, 'workdays_mask' => '1,3,5']);
        $this->connection()->execute('UPDATE users SET employment_start_date = "2025-06-05" WHERE id = :id', ['id' => $employee]);
        $calendar = new CalendarPolicyService($this->connection());
        $calendar->saveRegion('NW');
        $calendar->createClosure(['title' => 'Betrieb geschlossen', 'date_from' => '2025-06-13', 'date_to' => '2025-06-13']);
        $this->cutover($employee);
        $this->absence($employee, '2025-06-06', 'vacation', null, 480);
        $this->absence($employee, '2025-06-06', 'vacation', null, 480);
        $this->absence($employee, '2025-06-07', 'vacation', 'vacation_paid', 480);
        $this->absence($employee, '2025-06-09', 'sick', 'sick_paid', 0);
        $this->absence($employee, '2025-06-11', 'absent', 'unpaid_leave', 0);
        $this->absence($employee, '2025-06-16', 'absent', 'employer_release_paid', 480);

        $basis = $this->basis()->month($employee, '2025-06', $this->inJuly());
        self::assertSame(5280, $basis['contract_minutes']);
        self::assertSame(480, $basis['holiday_minutes']);
        self::assertSame(480, $basis['closure_minutes']);
        self::assertSame(4320, $basis['effective_minutes']);
        self::assertSame(['days' => 1, 'minutes' => 480], $basis['absence_categories']['paid_vacation']);
        self::assertSame(['days' => 0, 'minutes' => 0], $basis['absence_categories']['paid_sick']);
        self::assertSame(['days' => 1, 'minutes' => 480], $basis['absence_categories']['paid_other']);
        self::assertSame(['days' => 1, 'minutes' => 0], $basis['absence_categories']['unpaid']);
        self::assertSame(960, $basis['credited_minutes']);
        self::assertNull($basis['cumulative_balance_minutes']);
        $byCode = array_column($basis['blockers'], 'date', 'code');
        self::assertSame('2025-06-06', $byCode['absence_conflict']);
        self::assertSame('2025-06-07', $byCode['absence_invalid']);
        self::assertSame('2025-06-30', $byCode['booking_missing']);
    }

    public function testRunningMonthMissingCutoverAndRoundingRespectBerlinAndEmploymentDate(): void
    {
        $employee = $this->createUser(['target_hours_month' => 100.01]);
        $this->connection()->execute('UPDATE users SET employment_start_date = "2025-06-04" WHERE id = :id', ['id' => $employee]);
        $service = $this->basis();
        $beforeJulyBerlin = new DateTimeImmutable('2025-06-30T21:59:00Z');
        $basis = $service->month($employee, '2025-06', $beforeJulyBerlin);
        self::assertSame('2025-06-30', $basis['as_of_date']);
        self::assertSame(5429, $basis['contract_minutes']);
        self::assertNull($basis['cumulative_balance_minutes']);
        $codes = array_column($basis['blockers'], 'code');
        self::assertContains('cutover_missing', $codes);
        self::assertContains('month_open', $codes);
        self::assertNotContains('month_open', array_column($service->month($employee, '2025-06', $this->inJuly())['blockers'], 'code'));
        self::assertContains($employee, array_column($service->employees('2025-06'), 'user_id'));
    }

    public function testHashTracksJournalAndRelevantClosuresWithoutCountingProjectClosure(): void
    {
        $employee = $this->weeklyEmployee();
        $cutoverId = $this->cutover($employee);
        $service = $this->basis();
        $original = $service->month($employee, '2025-06', $this->inJuly());
        self::assertSame($original['source_hash'], $service->month($employee, '2025-06', $this->inJuly())['source_hash']);
        $journal = new AccountJournalService($this->connection());
        $journal->addTimeEntry($employee, '2025-06-26', 90, 'manual_adjustment', null, null, 'Korrektur', $employee, $employee, null, $cutoverId);
        $journal->addTimeEntry($employee, '2025-06-26', -30, 'payout', null, null, 'Historische Auszahlung', $employee, $employee, null, $cutoverId);
        $changed = $service->month($employee, '2025-06', $this->inJuly());
        self::assertNotSame($original['source_hash'], $changed['source_hash']);
        self::assertSame(60, $changed['journal_minutes']);
        self::assertContains('journal_ambiguous', array_column($changed['blockers'], 'code'));
        $project = $this->createProject();
        $this->connection()->execute(
            'INSERT INTO accounting_closures (closure_number, closure_type, period_start, period_end, project_id)
             VALUES ("PROJEKT-1", "project", "2025-06-01", "2025-06-30", :project)',
            ['project' => $project]
        );
        self::assertSame($changed['source_hash'], $service->month($employee, '2025-06', $this->inJuly())['source_hash']);
        $this->connection()->execute(
            'INSERT INTO accounting_closures (closure_number, closure_type, period_start, period_end, user_id, snapshot_hash)
             VALUES ("MONAT-1", "month", "2025-06-01", "2025-06-30", :user, :hash)',
            ['user' => $employee, 'hash' => str_repeat('a', 64)]
        );
        $final = $service->month($employee, '2025-06', $this->inJuly());
        self::assertNotSame($changed['source_hash'], $final['source_hash']);
        self::assertContains('period_closed', array_column($final['blockers'], 'code'));
        self::assertSame(['MONAT-1'], array_column($final['closures'], 'number'));
        self::assertFalse($final['closures'][0]['snapshot_available']);
    }

    public function testOpenAndOverlappingBookingsIdentifyAffectedRowsEvenWithWindowsDisabled(): void
    {
        $employee = $this->weeklyEmployee();
        $this->cutover($employee);
        $this->work($employee, '2025-06-02', 120);
        $firstId = $this->connection()->lastInsertId();
        $this->work($employee, '2025-06-02', 60);
        $secondId = $this->connection()->lastInsertId();
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, entry_type, start_time, source)
             VALUES (:user, "2025-06-03", "work", "08:00", "admin")',
            ['user' => $employee]
        );
        $openId = $this->connection()->lastInsertId();

        $service = $this->basis();
        $basis = $service->month($employee, '2025-06', $this->inJuly());
        $overlaps = array_filter($basis['blockers'], static fn (array $issue): bool => $issue['code'] === 'booking_overlap');
        self::assertSame([$firstId, $secondId], array_column($overlaps, 'timesheet_id'));
        $open = array_filter($basis['blockers'], static fn (array $issue): bool => $issue['code'] === 'booking_open');
        self::assertSame([$openId], array_column($open, 'timesheet_id'));
        self::assertSame(0, $basis['actual_minutes']);
        self::assertNull($basis['cumulative_balance_minutes']);

        $this->connection()->execute('UPDATE timesheets SET is_deleted = 1 WHERE id = :id', ['id' => $secondId]);
        $resolvedOverlap = $service->month($employee, '2025-06', $this->inJuly());
        self::assertSame(120, $resolvedOverlap['actual_minutes']);
        self::assertNotSame($basis['source_hash'], $resolvedOverlap['source_hash']);
        self::assertNotContains('booking_overlap', array_column($resolvedOverlap['blockers'], 'code'));
    }

    public function testUnassignedJournalFromThePreviousMonthBlocksFinancialSettlement(): void
    {
        $employee = $this->weeklyEmployee();
        $this->cutover($employee);
        $this->connection()->execute(
            'INSERT INTO time_account_entries (user_id, effective_date, minutes, entry_type, description)
             VALUES (:employee, "2025-06-26", 1800, "manual_adjustment", "Historische ungeklärte Zuordnung")',
            ['employee' => $employee],
        );
        $basis = $this->basis()->month($employee, '2025-07', new DateTimeImmutable('2025-08-02', new DateTimeZone('Europe/Berlin')));
        self::assertSame(0, $basis['journal_minutes']);
        self::assertContains('journal_ambiguous', array_column($basis['blockers'], 'code'));
    }

    private function basis(): PayrollBasisService
    {
        return new PayrollBasisService($this->connection());
    }

    private function weeklyEmployee(): int
    {
        return $this->createUser(['target_hours_mode' => 'week', 'target_hours_week' => 40]);
    }

    private function cutover(int $employee, int $openingMinutes = 0): int
    {
        $service = new EmployeeAccountCutoverService($this->connection(), new AccountJournalService($this->connection()));
        $cutover = $service->finalize([
            'user_id' => $employee,
            'effective_from' => '2025-06-01',
            'opening_time_balance_minutes' => $openingMinutes,
            'leave_year' => 2025,
            'annual_leave_entitlement_days' => 30,
            'opening_remaining_leave_days' => 30,
        ], $employee);

        return (int) $cutover['id'];
    }

    private function absence(int $employee, string $date, string $type, ?string $reason, int $minutes): void
    {
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, entry_type, absence_reason_code, credited_minutes, source)
             VALUES (:user, :date, :type, :reason, :minutes, "admin")',
            ['user' => $employee, 'date' => $date, 'type' => $type, 'reason' => $reason, 'minutes' => $minutes]
        );
    }

    private function work(int $employee, string $date, int $minutes): void
    {
        $breakMinutes = $minutes > 360 ? 30 : 0;
        $grossMinutes = $minutes + $breakMinutes;
        $end = (new DateTimeImmutable($date . ' 08:00'))->modify('+' . $grossMinutes . ' minutes')->format('H:i');
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, entry_type, start_time, end_time, gross_minutes, break_minutes, net_minutes, source)
             VALUES (:user, :date, "work", "08:00", :end, :gross, :break_minutes, :net, "admin")',
            ['user' => $employee, 'date' => $date, 'end' => $end, 'gross' => $grossMinutes, 'break_minutes' => $breakMinutes, 'net' => $minutes]
        );
    }

    private function inJuly(): DateTimeImmutable
    {
        return new DateTimeImmutable('2025-07-01 00:01', new DateTimeZone('Europe/Berlin'));
    }
}
