<?php

declare(strict_types=1);

namespace App\Domain\Payroll;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\DailyTargetService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Domain\TimeAccounts\TimeAccountService;
use App\Domain\Timesheets\PausePolicyService;
use App\Domain\Timesheets\TimesheetOverlap;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\WorkTime\WorkTimePolicyService;
use App\Domain\WorkTime\WorkTimePreviewService;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class PayrollBasisService
{
    public function __construct(private DatabaseConnection $connection, private bool $workTimeEnabled = false)
    {
    }

    /**
     * The adjustment service calls this method again under the accounting locks.
     * Request-scoped policy caches must begin empty on every calculation.
     */
    public function month(int $employeeId, string $month, ?DateTimeImmutable $now = null): array
    {
        [$start, $end] = $this->monthBounds($month);
        $today = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $asOf = $start > $today ? null : min($end, $today);
        $employee = $this->connection->fetchOne(
            'SELECT id, employee_number, first_name, last_name, employment_status, employment_start_date,
                    time_tracking_required, target_hours_month, target_hours_mode, target_hours_week, workdays_mask, is_deleted
             FROM users WHERE id = :employee',
            ['employee' => $employeeId]
        );
        if ($employee === null) {
            throw new InvalidArgumentException('Der Mitarbeiter wurde nicht gefunden.');
        }

        $calendar = new CalendarPolicyService($this->connection);
        $targets = new DailyTargetService($calendar);
        $journal = new AccountJournalService($this->connection);
        $cutovers = new EmployeeAccountCutoverService($this->connection, $journal);
        $cutover = $cutovers->activeCutover($employeeId);
        $cutoverId = $cutover === null ? null : (int) $cutover['id'];
        $cutoverDate = $cutover['effective_from'] ?? null;
        $calculationStart = $cutoverDate !== null && $cutoverDate <= $end ? max($start, $cutoverDate) : $start;
        $hasPeriodData = $asOf !== null && $asOf >= $calculationStart;
        $activeInPeriod = $asOf !== null && $cutoverDate !== null && $cutoverDate <= $asOf;
        $days = $hasPeriodData ? $targets->breakdown($employee, $calculationStart, $asOf) : [];
        $bookings = $hasPeriodData ? $this->bookings($employeeId, $calculationStart, $asOf) : [];
        $closures = $this->closures($employeeId, $start, $end);
        $blockers = [];

        if ($end >= $today) {
            $blockers[] = $this->blocker('month_open', 'Der Kalendermonat ist noch nicht abgeschlossen. Die Werte dienen zur Vorschau.');
        }
        if ($cutoverId === null) {
            $blockers[] = $this->blocker('cutover_missing', 'Zeitkonto noch nicht eingerichtet.');
        } elseif (!$activeInPeriod) {
            $blockers[] = $this->blocker('cutover_not_active', 'Der Zeitkonto-Stichtag ist für den ausgewählten Zeitraum noch nicht wirksam.', $cutoverDate);
        }
        if ($closures !== []) {
            $blockers[] = $this->blocker('period_closed', 'Für diesen Zeitraum liegt ein festgeschriebener Zeitnachweis vor. Den Nachweis ansehen und eine erforderliche Korrektur im offenen Zeitraum dokumentieren.');
        }

        $analysis = $this->analyzeBookings($employee, $bookings, $days, $today, $blockers);
        $journalEntries = $activeInPeriod ? $this->journalEntries($journal, $employeeId, $calculationStart, $asOf, $cutoverId) : [];
        if ($hasPeriodData) {
            $this->flagAmbiguousJournal($employeeId, $activeInPeriod ? $cutoverDate : $calculationStart, $asOf, $journalEntries, $blockers);
        }

        $pauseDays = [];
        $workTime = [];
        if ($bookings !== []) {
            [$pauseDays, $workTime] = $this->workEvidence(
                $employeeId, $calculationStart, $asOf, $blockers,
                new TimesheetPauseService($this->connection, new PausePolicyService($this->connection)),
                new WorkTimePolicyService($this->connection, $this->workTimeEnabled),
            );
        }
        $priorBalance = null;
        $priorIssue = null;
        $account = null;
        if ($activeInPeriod) {
            $account = (new TimeAccountService($this->connection, $calendar, $targets, $journal, $cutovers))
                ->monthlyAccount($employeeId, (int) substr($month, 0, 4), (int) substr($month, 5, 2), $asOf);
            $priorBalance = $account['opening_balance_at_period_start_minutes'];
            if ($priorBalance === null) {
                $blockers[] = $this->blocker('prior_balance_unresolved', 'Der Vortrag ist wegen strittiger Arbeitsbuchungen noch nicht berechenbar.');
            } elseif ($cutoverDate < $calculationStart) {
                $priorIssue = $this->connection->fetchOne(
                    'SELECT id, work_date FROM timesheets
                     WHERE user_id = :employee AND work_date >= :cutover AND work_date < :period_start
                       AND entry_type = "work" AND COALESCE(is_deleted, 0) = 0 AND (start_time IS NULL OR end_time IS NULL)
                     ORDER BY work_date, id LIMIT 1',
                    ['employee' => $employeeId, 'cutover' => $cutoverDate, 'period_start' => $calculationStart]
                );
                if ($priorIssue !== null) {
                    $dateLabel = (new DateTimeImmutable($priorIssue['work_date']))->format('d.m.Y');
                    $blockers[] = $this->blocker('prior_balance_unresolved', 'Der Vortrag enthält noch eine offene Arbeitsbuchung vom ' . $dateLabel . '.');
                }
            }
        }

        $credited = array_sum(array_column($analysis['absences'], 'minutes'));
        $actual = $analysis['work_minutes'];
        $effective = array_sum(array_column($days, 'effective_minutes'));
        $accounted = $actual + $credited;
        $journalMinutes = array_sum(array_map(static fn (array $entry): int => (int) $entry['minutes'], $journalEntries));
        $rawDelta = $accounted - $effective;
        $monthlyBalance = $rawDelta + $journalMinutes;
        $accountAgrees = $account === null || $account['period_delta_minutes'] === $monthlyBalance;
        if (!$accountAgrees && $account['period_delta_minutes'] !== null) {
            $blockers[] = $this->blocker('basis_mismatch', 'Die belegten Zeiten weichen vom gespeicherten Zeitkonto ab. Bitte vor einem Ausgleich klären.');
        }
        $cumulativeBalance = $priorBalance === null || $priorIssue !== null || !$accountAgrees ? null : $priorBalance + $monthlyBalance;

        $source = [
            'version' => 1,
            'month' => $month,
            'as_of' => $asOf,
            'calculation_start' => $calculationStart,
            'employee' => $employee,
            'cutover' => [$cutoverId, $cutoverDate, $cutover['opening_time_balance_minutes'] ?? null],
            'calendar_region' => $calendar->currentRegion(),
            'days' => $days,
            'bookings' => $bookings,
            'journal_entries' => array_map(static fn (array $entry): array => array_intersect_key($entry, array_flip([
                'id', 'effective_date', 'entry_type', 'minutes', 'source_type', 'source_id', 'reversal_of_id', 'is_open',
            ])), $journalEntries),
            'closures' => $closures,
            'blockers' => array_map(static fn (array $blocker): array => [$blocker['code'], $blocker['date'], $blocker['timesheet_id']], $blockers),
            'prior_balance' => $priorBalance,
            'prior_issue' => $priorIssue,
            'pause_days' => array_map(static fn (array $day): array => $day['is_running'] ? ['is_running' => true] : $day, $pauseDays),
            'work_time' => $workTime,
        ];

        return [
            'user_id' => $employeeId,
            'employee_number' => (string) $employee['employee_number'],
            'employee_name' => $this->employeeName($employee),
            'month' => $month,
            'period_start' => $start,
            'period_end' => $end,
            'as_of_date' => $asOf,
            'calculation_start' => $calculationStart,
            'cutover_id' => $cutoverId,
            'cutover_date' => $cutoverDate,
            'contract_minutes' => array_sum(array_column($days, 'contract_minutes')),
            'effective_minutes' => $effective,
            'holiday_minutes' => array_sum(array_column($days, 'holiday_reduction_minutes')),
            'closure_minutes' => array_sum(array_column($days, 'company_closure_reduction_minutes')),
            'actual_minutes' => $actual,
            'credited_minutes' => $credited,
            'absence_categories' => $analysis['absences'],
            'absence_days' => $analysis['details'],
            'accounted_minutes' => $accounted,
            'raw_delta_minutes' => $rawDelta,
            'journal_minutes' => $journalMinutes,
            'prior_balance_minutes' => $priorBalance,
            'monthly_balance_minutes' => $monthlyBalance,
            'cumulative_balance_minutes' => $cumulativeBalance,
            'journal_entries' => $journalEntries,
            'blockers' => $blockers,
            'source_hash' => hash('sha256', json_encode($source, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)),
            'work_time' => $workTime,
            'closures' => $closures,
        ];
    }

    /** Check the working-time evidence behind the carry only for an otherwise eligible financial position. */
    public function priorWorkEvidenceBlocker(array $basis): ?array
    {
        $cutover = $basis['cutover_date'];
        $calculationStart = $basis['calculation_start'];
        if ($cutover === null || $cutover >= $calculationStart) {
            return null;
        }

        $employeeId = $basis['user_id'];
        $end = (new DateTimeImmutable($calculationStart))->modify('-1 day')->format('Y-m-d');
        $pauses = new TimesheetPauseService($this->connection, new PausePolicyService($this->connection));
        $policies = new WorkTimePolicyService($this->connection, $this->workTimeEnabled);
        $ranges = [];
        $firstModelDay = $pauses->firstModelDayBefore($employeeId, $calculationStart, $cutover);
        if ($firstModelDay !== null) {
            // A day with a pause snapshot can be linked to the preceding work day.
            $firstLinkedDay = (new DateTimeImmutable($firstModelDay))->modify('-1 day')->format('Y-m-d');
            $ranges[] = [max($cutover, $firstLinkedDay), $end];
        }
        if ($policies->enabled()) {
            foreach ($policies->listAssignments($employeeId) as $assignment) {
                $from = max($cutover, $assignment['effective_from']);
                $to = min($end, $assignment['effective_to'] ?? $end);
                if ($from <= $to) {
                    $ranges[] = [$from, $to];
                }
            }
        }

        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $nextUnchecked = $cutover;
        foreach ($ranges as [$from, $to]) {
            for ($day = max($from, $nextUnchecked); $day <= $to; $day = $nextUnchecked) {
                $monthEnd = (new DateTimeImmutable($day))->modify('last day of this month')->format('Y-m-d');
                $chunkEnd = min($to, $monthEnd);
                $blockers = [];
                $this->workEvidence($employeeId, $day, $chunkEnd, $blockers, $pauses, $policies);
                if ($blockers !== []) {
                    usort($blockers, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
                    $blocker = $blockers[0];
                    $date = (new DateTimeImmutable($blocker['date']))->format('d.m.Y');
                    $blocker['message'] = 'Bitte prüfen Sie den Arbeitszeitnachweis im Vortrag vom ' . $date . '. ' . $blocker['message'];
                    $blocker['in_carry'] = true;

                    return $blocker;
                }
                $nextUnchecked = (new DateTimeImmutable($chunkEnd))->modify('+1 day')->format('Y-m-d');
            }
        }

        return null;
    }

    public function employees(string $month): array
    {
        [$start, $end] = $this->monthBounds($month);
        $payrollHistory = $this->connection->tableExists('payroll_revisions')
            ? ' OR EXISTS (SELECT 1 FROM payroll_revisions p WHERE p.user_id = u.id AND p.month = :payroll_month)'
            : '';
        $bindings = [
            'employment_end' => $end,
            'booking_start' => $start,
            'booking_end' => $end,
            'closure_start' => $start,
            'closure_end' => $end,
            'item_start' => $start,
            'item_end' => $end,
        ];
        if ($payrollHistory !== '') {
            $bindings['payroll_month'] = $month;
        }
        $rows = $this->connection->fetchAll(
            'SELECT u.id, u.employee_number, u.first_name, u.last_name
             FROM users u
             WHERE (u.employment_status = "active" AND u.time_tracking_required = 1 AND COALESCE(u.is_deleted, 0) = 0
                    AND (u.employment_start_date IS NULL OR u.employment_start_date <= :employment_end))
                OR EXISTS (SELECT 1 FROM timesheets t WHERE t.user_id = u.id AND COALESCE(t.is_deleted, 0) = 0
                           AND t.work_date BETWEEN :booking_start AND :booking_end)
                OR EXISTS (SELECT 1 FROM accounting_closures c
                           WHERE c.user_id = u.id AND c.project_id IS NULL AND c.status IN ("final", "correction")
                             AND c.closure_type <> "project"
                             AND COALESCE(c.source_type, "") <> "employee_account_cutover"
                             AND c.period_end >= :closure_start AND c.period_start <= :closure_end)
                OR EXISTS (SELECT 1 FROM accounting_closure_items i
                           JOIN accounting_closures c ON c.id = i.closure_id
                           WHERE i.user_id = u.id AND c.project_id IS NULL AND c.status IN ("final", "correction")
                             AND c.closure_type <> "project"
                             AND COALESCE(c.source_type, "") <> "employee_account_cutover"
                             AND i.work_date BETWEEN :item_start AND :item_end)' . $payrollHistory . '
             ORDER BY u.last_name, u.first_name, u.id',
            $bindings
        );

        return array_map(fn (array $row): array => [
            'user_id' => (int) $row['id'],
            'employee_number' => (string) $row['employee_number'],
            'employee_name' => $this->employeeName($row),
        ], $rows);
    }

    private function employeeName(array $employee): string
    {
        return trim($employee['first_name'] . ' ' . $employee['last_name']);
    }

    private function monthBounds(string $month): array
    {
        if (!preg_match('/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/', $month)) {
            throw new InvalidArgumentException('Bitte einen gültigen Abrechnungsmonat wählen.');
        }
        $start = new DateTimeImmutable($month . '-01', new DateTimeZone('Europe/Berlin'));
        return [$start->format('Y-m-d'), $start->modify('last day of this month')->format('Y-m-d')];
    }

    private function bookings(int $employeeId, string $start, string $end): array
    {
        return $this->connection->fetchAll(
            'SELECT t.id, t.work_date, t.start_time, t.end_time, t.entry_type, t.absence_reason_code,
                    t.net_minutes, t.credited_minutes, t.break_minutes, t.modelled_break_minutes, t.row_start,
                    ' . TimesheetOverlap::disputedSql('t') . ' AS booking_overlap
             FROM timesheets t
             WHERE t.user_id = :employee AND t.work_date BETWEEN :date_start AND :date_end AND COALESCE(t.is_deleted, 0) = 0
             ORDER BY t.work_date, t.start_time, t.id',
            ['employee' => $employeeId, 'date_start' => $start, 'date_end' => $end]
        );
    }

    private function analyzeBookings(array $employee, array $rows, array $days, string $today, array &$blockers): array
    {
        $absences = array_fill_keys(['paid_sick', 'paid_vacation', 'paid_other', 'unpaid'], ['days' => 0, 'minutes' => 0]);
        $workMinutes = 0;
        $absenceDetails = [];
        $daysWithWork = $absencesByDate = [];
        foreach ($rows as $booking) {
            $date = $booking['work_date'];
            if ($booking['entry_type'] === 'work') {
                $daysWithWork[$date] = true;
                if (!$booking['start_time'] || !$booking['end_time']) {
                    $blockers[] = $this->blocker('booking_open', 'Eine Arbeitsbuchung ist noch offen oder unvollständig.', $date, (int) $booking['id']);
                } elseif (!empty($booking['booking_overlap'])) {
                    $blockers[] = $this->blocker('booking_overlap', TimesheetOverlap::MESSAGE, $date, (int) $booking['id']);
                } else {
                    $workMinutes += (int) $booking['net_minutes'];
                }
                if ((int) $booking['credited_minutes'] !== 0) {
                    $blockers[] = $this->blocker('absence_invalid', 'Eine Arbeitsbuchung enthält eine unerwartete Abwesenheitsgutschrift.', $date, (int) $booking['id']);
                }
                continue;
            }

            $effective = (int) ($days[$date]['effective_minutes'] ?? 0);
            $category = $this->absenceCategory($booking);
            $credit = (int) $booking['credited_minutes'];
            $calendarHoliday = $booking['entry_type'] === 'holiday' && $category === null && $effective === 0;
            if (($category === null && !$calendarHoliday)
                || $credit < 0
                || ($credit > 0 && ($category === 'unpaid' || $effective === 0))
                || ($category !== null && $category !== 'unpaid' && $effective > 0 && $credit === 0)) {
                $blockers[] = $this->blocker('absence_invalid', 'Abwesenheitsart oder Zeitgutschrift ist unklar. Bitte die Buchung prüfen.', $date, (int) $booking['id']);
            }
            if (!$calendarHoliday) {
                $absencesByDate[$date][] = [$category, $credit, (int) $booking['id'], $booking['absence_reason_code']];
            }
        }

        foreach ($absencesByDate as $date => $dayAbsences) {
            $parallelWork = isset($daysWithWork[$date]);
            if (count($dayAbsences) > 1 || $parallelWork) {
                $blockers[] = $this->blocker('absence_conflict', 'Für diesen Tag stehen mehrere ganztägige Abwesenheiten oder Arbeit und Abwesenheit nebeneinander.', $date, $dayAbsences[0][2]);
            }
            $sameEvidence = array_unique(array_map(static fn (array $item): string => $item[0] . ':' . $item[1], $dayAbsences));
            $firstCounts = !$parallelWork && count($sameEvidence) === 1 && (int) ($days[$date]['effective_minutes'] ?? 0) > 0;
            foreach ($dayAbsences as $index => [$category, $credit, $id, $reason]) {
                $absenceDetails[] = [
                    'date' => $date,
                    'timesheet_id' => $id,
                    'category' => $category,
                    'reason_code' => $reason,
                    'credited_minutes' => $credit,
                    'counted' => $category !== null && $index === 0 && $firstCounts,
                ];
            }
            [$category, $credit] = $dayAbsences[0];
            if ($category !== null && $firstCounts) {
                ++$absences[$category]['days'];
                if ($category !== 'unpaid') {
                    $absences[$category]['minutes'] += max(0, $credit);
                }
            }
        }

        if ($employee['employment_status'] === 'active' && !empty($employee['time_tracking_required']) && empty($employee['is_deleted'])) {
            foreach ($days as $date => $day) {
                if ($date < $today && $day['effective_minutes'] > 0
                    && !isset($daysWithWork[$date]) && !isset($absencesByDate[$date])) {
                    $blockers[] = $this->blocker('booking_missing', 'Für diesen Solltag fehlt eine Arbeits- oder Abwesenheitsbuchung.', $date);
                }
            }
        }

        return ['work_minutes' => $workMinutes, 'absences' => $absences, 'details' => $absenceDetails];
    }

    private function absenceCategory(array $booking): ?string
    {
        $type = $booking['entry_type'];
        $reason = $booking['absence_reason_code'];
        return match (true) {
            $type === 'vacation' && ($reason === 'vacation_paid' || $reason === null) => 'paid_vacation',
            $type === 'sick' && ($reason === 'sick_paid' || ($reason === null && (int) $booking['credited_minutes'] > 0)) => 'paid_sick',
            $type === 'absent' && in_array($reason, ['paid_leave', 'employer_release_paid'], true),
            $type === 'holiday' && $reason === 'employer_release_paid' => 'paid_other',
            $type === 'sick' && $reason === 'sick_unpaid',
            $type === 'absent' && in_array($reason, ['unpaid_leave', 'unexcused_absence'], true),
            $type === 'vacation' && $reason === 'unpaid_leave' => 'unpaid',
            default => null,
        };
    }

    private function workEvidence(
        int $employeeId,
        string $start,
        string $end,
        array &$blockers,
        TimesheetPauseService $pauses,
        WorkTimePolicyService $policies,
    ): array {
        $pauseDays = $pauses->assessmentsForPeriod($employeeId, $start, $end);
        foreach ($pauseDays as $date => $assessment) {
            if ($assessment['actual_work_minutes'] === null || $assessment['is_running']
                || $assessment['calculation_status'] === 'needs_clarification') {
                $blockers[] = $this->blocker('pause_unresolved', 'Die Arbeitszeit ist wegen ungeklärter Pausen noch nicht eindeutig ermittelt.', $date);
            }
        }

        $preview = new WorkTimePreviewService($this->connection, $policies);
        $preview->setPauseService($pauses);
        $workTime = $preview->forUserPeriod($employeeId, $start, $end);
        foreach ($workTime['rows'] as $row) {
            if (!empty($row['policy']) && empty($row['booking_overlap']) && !empty($row['calculation']['unresolved'])) {
                $blockers[] = $this->blocker('work_time_unresolved', 'Die Kernarbeitszeit oder ihre Freigabe ist noch zu klären.', $row['work_date'], (int) $row['timesheet_id']);
            } elseif ((int) ($row['calculation']['outside_rejected_minutes'] ?? 0) > 0) {
                $blockers[] = $this->blocker('work_time_rejected', 'Abgelehnte Außenzeit ist im Zeitkonto enthalten. Die Grundlage für einen Ausgleich muss geprüft werden.', $row['work_date'], (int) $row['timesheet_id']);
            }
        }

        return [$pauseDays, $workTime];
    }

    private function journalEntries(AccountJournalService $journal, int $employeeId, string $start, string $end, int $cutoverId): array
    {
        $entries = [];
        $offset = 0;
        do {
            $page = $journal->timeEntriesForUser($employeeId, $start, $end, $cutoverId, 500, $offset);
            foreach ($page as $entry) {
                if ($entry['entry_type'] !== 'opening_balance') {
                    $entries[] = $entry;
                }
            }
            $offset += count($page);
        } while (count($page) === 500);

        return $entries;
    }

    private function flagAmbiguousJournal(int $employeeId, string $start, string $end, array $entries, array &$blockers): void
    {
        $reversedInPeriod = array_fill_keys(array_filter(array_column($entries, 'reversal_of_id')), true);
        foreach ($entries as $entry) {
            if ($entry['entry_type'] === 'payout' && !isset($reversedInPeriod[$entry['id']])) {
                $blockers[] = $this->blocker('journal_ambiguous', 'Eine frühere Auszahlung ist im Journal erfasst. Ihre Zuordnung zur Lohnabrechnung muss geprüft werden.', $entry['effective_date']);
            }
        }
        $unassigned = $this->connection->fetchOne(
            'SELECT effective_date FROM time_account_entries
             WHERE user_id = :employee AND effective_date BETWEEN :date_start AND :date_end AND cutover_id IS NULL AND minutes <> 0
             ORDER BY effective_date, id LIMIT 1',
            ['employee' => $employeeId, 'date_start' => $start, 'date_end' => $end]
        );
        if ($unassigned !== null) {
            $blockers[] = $this->blocker('journal_ambiguous', 'Eine historische Journalbuchung kann keinem Zeitkonto-Stichtag eindeutig zugeordnet werden.', $unassigned['effective_date']);
        }
    }

    private function closures(int $employeeId, string $start, string $end): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT id, closure_number, closure_type, period_start, period_end, snapshot_hash,
                    document_summary_json IS NOT NULL AS snapshot_available
             FROM accounting_closures
             WHERE status IN ("final", "correction") AND project_id IS NULL AND closure_type <> "project"
               AND (user_id IS NULL OR user_id = :employee)
               AND COALESCE(source_type, "") <> "employee_account_cutover"
               AND period_end >= :date_start AND period_start <= :date_end
             ORDER BY period_start, period_end, id',
            ['employee' => $employeeId, 'date_start' => $start, 'date_end' => $end]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'number' => $row['closure_number'],
            'type' => $row['closure_type'],
            'period_start' => $row['period_start'],
            'period_end' => $row['period_end'],
            'snapshot_hash' => $row['snapshot_hash'],
            'covers_period' => $row['period_start'] <= $start && $row['period_end'] >= $end,
            'snapshot_available' => (bool) $row['snapshot_available'],
        ], $rows);
    }

    private function blocker(string $code, string $message, ?string $date = null, ?int $timesheetId = null): array
    {
        return ['code' => $code, 'message' => $message, 'date' => $date, 'timesheet_id' => $timesheetId];
    }
}
