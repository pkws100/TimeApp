<?php

declare(strict_types=1);

namespace App\Domain\Timesheets;

use App\Domain\Calendar\CalendarPolicyProvider;
use App\Domain\Personnel\PersonnelEventService;
use App\Domain\Users\UserWorkdayPolicy;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;

final class AdminCalendarService
{
    private ?array $activeUsers = null;
    private UserWorkdayPolicy $userWorkdayPolicy;

    public function __construct(
        private DatabaseConnection $connection,
        private AdminBookingService $bookingService,
        private ?CalendarPolicyProvider $calendarPolicyService = null,
        private ?PersonnelEventService $personnelEventService = null,
        ?UserWorkdayPolicy $userWorkdayPolicy = null
    ) {
        $this->userWorkdayPolicy = $userWorkdayPolicy ?? new UserWorkdayPolicy();
    }

    public function month(string $monthInput = '', bool $includeBookings = true, bool $includePersonnel = true): array
    {
        $monthStart = $this->normalizeMonth($monthInput);
        $monthEnd = $monthStart->modify('last day of this month');
        $gridStart = $monthStart->modify('monday this week');
        $gridEnd = $monthEnd->modify('sunday this week');
        $bookings = $includeBookings ? $this->bookingService->list([
            'date_from' => $gridStart->format('Y-m-d'),
            'date_to' => $gridEnd->format('Y-m-d'),
            'project_id' => '',
            'user_id' => '',
            'entry_type' => '',
            'scope' => 'all',
        ]) : [];
        $bookingsByDate = $this->groupBookingsByDate($bookings);
        $personnelEventsByDate = $includePersonnel
            ? $this->groupPersonnelEventsByDate($this->personnelEventsBetween($gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d')))
            : [];
        $days = [];

        for ($cursor = $gridStart; $cursor <= $gridEnd; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $dayBookings = $bookingsByDate[$date] ?? [];
            $summary = $includeBookings ? $this->summarizeDay($date, $dayBookings) : ['date' => $date, 'status' => 'neutral'];
            $summary['personnel_events'] = $personnelEventsByDate[$date] ?? [];
            $summary['personnel_event_count'] = count($summary['personnel_events']);
            $summary['is_current_month'] = $cursor->format('Y-m') === $monthStart->format('Y-m');
            $summary['weekday'] = (int) $cursor->format('N');
            $summary['day_number'] = (int) $cursor->format('j');
            $days[] = $summary;
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'label' => $this->monthLabel($monthStart),
            'previous_month' => $monthStart->modify('-1 month')->format('Y-m'),
            'next_month' => $monthStart->modify('+1 month')->format('Y-m'),
            'today' => (new DateTimeImmutable())->format('Y-m-d'),
            'days' => $days,
            'totals' => $this->monthTotals($days),
        ];
    }

    public function day(string $dateInput = '', bool $includeBookings = true, bool $includePersonnel = true): array
    {
        $date = $this->normalizeDate($dateInput)->format('Y-m-d');
        $bookings = $includeBookings ? $this->bookingService->list([
            'date_from' => $date,
            'date_to' => $date,
            'project_id' => '',
            'user_id' => '',
            'entry_type' => '',
            'scope' => 'all',
        ]) : [];
        $activeBookings = $this->activeBookings($bookings);

        return [
            'date' => $date,
            'label' => $this->dateLabel(new DateTimeImmutable($date)),
            'summary' => $includeBookings ? $this->summarizeDay($date, $bookings) : [],
            'bookings' => $bookings,
            'assets' => $includeBookings ? $this->assetsForDay($date, $activeBookings) : [],
            'personnel_events' => $includePersonnel ? $this->personnelEventsBetween($date, $date) : [],
        ];
    }

    public function normalizeMonth(string $monthInput = ''): DateTimeImmutable
    {
        $monthInput = trim($monthInput);

        if (!preg_match('/^\d{4}-\d{2}$/', $monthInput)) {
            return new DateTimeImmutable('first day of this month');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $monthInput . '-01');
        $errors = DateTimeImmutable::getLastErrors();

        if ($date instanceof DateTimeImmutable && $date->format('Y-m') === $monthInput && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))) {
            return $date;
        }

        return new DateTimeImmutable('first day of this month');
    }

    public function normalizeDate(string $dateInput = ''): DateTimeImmutable
    {
        $dateInput = trim($dateInput);

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)) {
            return new DateTimeImmutable('today');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateInput);
        $errors = DateTimeImmutable::getLastErrors();

        if ($date instanceof DateTimeImmutable && $date->format('Y-m-d') === $dateInput && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))) {
            return $date;
        }

        return new DateTimeImmutable('today');
    }

    public function summarizeDay(string $date, array $bookings): array
    {
        $activeBookings = $this->activeBookings($bookings);
        $dayPolicy = $this->dayPolicy($date);
        $activeWorkBookings = array_values(array_filter(
            $activeBookings,
            static fn (array $booking): bool => (string) ($booking['entry_type'] ?? 'work') === 'work'
        ));
        $activeAbsenceBookings = array_values(array_filter(
            $activeBookings,
            fn (array $booking): bool => in_array($this->semanticEntryType($booking), ['sick', 'vacation', 'holiday', 'absent'], true)
        ));
        $absenceCounts = $this->absenceCounts($activeAbsenceBookings);
        $bookedUserIds = array_values(array_unique(array_filter(array_map(
            static fn (array $booking): ?int => isset($booking['user_id']) ? (int) $booking['user_id'] : null,
            $activeBookings
        ))));
        $missingUsers = $this->missingUsers($date, $bookedUserIds);
        $missingCount = count($missingUsers);
        $hasProblem = false;

        foreach ($activeBookings as $booking) {
            $entryType = (string) ($booking['entry_type'] ?? 'work');

            if ($entryType === 'work' && (trim((string) ($booking['start_time'] ?? '')) === '' || trim((string) ($booking['end_time'] ?? '')) === '')) {
                $hasProblem = true;
                break;
            }

            if (!empty($booking['booking_overlap']) || !empty($booking['needs_project_assignment'])) {
                $hasProblem = true;
                break;
            }
        }

        $status = 'empty';
        $statusLabel = 'Keine Buchung';

        if ($hasProblem) {
            $status = 'issue';
            $statusLabel = 'Pruefen';
        } elseif ($missingCount > 0) {
            $status = 'missing';
            $statusLabel = 'Fehlend';
        } elseif ($activeAbsenceBookings !== [] && $activeWorkBookings === []) {
            $status = 'absence';
            $statusLabel = 'Abwesenheit';
        } elseif ($activeWorkBookings !== []) {
            $status = 'ok';
            $statusLabel = 'Sauber';
        } elseif ((bool) ($dayPolicy['is_company_closure'] ?? false)) {
            $status = 'closure';
            $statusLabel = 'Betriebsurlaub';
        } elseif ((bool) ($dayPolicy['is_public_holiday'] ?? false)) {
            $status = 'holiday';
            $statusLabel = 'Feiertag';
        }

        return [
            'date' => $date,
            'status' => $status,
            'status_label' => $statusLabel,
            'calendar_policy' => $dayPolicy,
            'is_public_holiday' => (bool) ($dayPolicy['is_public_holiday'] ?? false),
            'holiday_name' => $dayPolicy['holiday_name'] ?? null,
            'is_company_closure' => (bool) ($dayPolicy['is_company_closure'] ?? false),
            'closure_titles' => $dayPolicy['closure_titles'] ?? [],
            'time_tracking_required' => (bool) ($dayPolicy['time_tracking_required'] ?? true),
            'booking_count' => count($bookings),
            'active_booking_count' => count($activeBookings),
            'work_booking_count' => count($activeWorkBookings),
            'absence_count' => count($activeAbsenceBookings),
            'missing_count' => $missingCount,
            'missing_users' => $missingUsers,
            'sick_count' => $absenceCounts['sick'],
            'vacation_count' => $absenceCounts['vacation'],
            'holiday_count' => $absenceCounts['holiday'],
            'stored_absent_count' => $absenceCounts['absent'],
            'employee_count' => count(array_unique(array_filter(array_map(
                static fn (array $booking): ?int => isset($booking['user_id']) ? (int) $booking['user_id'] : null,
                $activeBookings
            )))),
            'net_minutes' => array_sum(array_map(
                static fn (array $booking): int => empty($booking['booking_overlap']) ? (int) ($booking['net_minutes'] ?? 0) : 0,
                $activeBookings
            )),
            'booking_overlap' => (bool) array_filter($activeBookings, static fn (array $booking): bool => !empty($booking['booking_overlap'])),
            'issue_count' => $hasProblem ? $this->issueCount($activeBookings) : 0,
        ];
    }

    private function assetsForDay(string $date, array $bookings): array
    {
        if ($bookings === [] || !$this->connection->tableExists('asset_assignments') || !$this->connection->tableExists('assets')) {
            return [];
        }

        $dayStart = $date . ' 00:00:00';
        $dayEnd = $date . ' 23:59:59';
        $projectIds = array_values(array_unique(array_filter(array_map(
            static fn (array $booking): ?int => isset($booking['project_id']) ? (int) $booking['project_id'] : null,
            $bookings
        ))));
        $userIds = array_values(array_unique(array_filter(array_map(
            static fn (array $booking): ?int => isset($booking['user_id']) ? (int) $booking['user_id'] : null,
            $bookings
        ))));
        $clauses = [];
        $bindings = [
            'day_start' => $dayStart,
            'day_end' => $dayEnd,
        ];

        foreach ($projectIds as $index => $projectId) {
            $key = 'project_id_' . $index;
            $bindings[$key] = $projectId;
            $clauses[] = 'asset_assignments.project_id = :' . $key;
        }

        foreach ($userIds as $index => $userId) {
            $key = 'user_id_' . $index;
            $bindings[$key] = $userId;
            $clauses[] = 'asset_assignments.user_id = :' . $key;
        }

        if ($clauses === []) {
            return [];
        }

        return $this->connection->fetchAll(
            'SELECT
                assets.id,
                assets.asset_type,
                assets.name,
                assets.identifier,
                assets.status,
                asset_assignments.project_id,
                asset_assignments.user_id,
                asset_assignments.assigned_from,
                asset_assignments.assigned_until,
                asset_assignments.notes
             FROM asset_assignments
             INNER JOIN assets ON assets.id = asset_assignments.asset_id
             WHERE COALESCE(assets.is_deleted, 0) = 0
               AND asset_assignments.assigned_from <= :day_end
               AND (asset_assignments.assigned_until IS NULL OR asset_assignments.assigned_until >= :day_start)
               AND (' . implode(' OR ', $clauses) . ')
             ORDER BY assets.asset_type ASC, assets.name ASC',
            $bindings
        );
    }

    private function activeBookings(array $bookings): array
    {
        return array_values(array_filter(
            $bookings,
            static fn (array $booking): bool => (int) ($booking['is_deleted'] ?? 0) === 0
        ));
    }

    private function groupBookingsByDate(array $bookings): array
    {
        $grouped = [];

        foreach ($bookings as $booking) {
            $date = (string) ($booking['work_date'] ?? '');

            if ($date === '') {
                continue;
            }

            $grouped[$date][] = $booking;
        }

        return $grouped;
    }

    private function personnelEventsBetween(string $dateFrom, string $dateTo): array
    {
        if (!$this->personnelEventService instanceof PersonnelEventService) {
            return [];
        }

        return $this->personnelEventService->calendarEvents($dateFrom, $dateTo);
    }

    private function groupPersonnelEventsByDate(array $events): array
    {
        $grouped = [];

        foreach ($events as $event) {
            $date = (string) ($event['marker_date'] ?? $event['due_on'] ?? '');

            if ($date === '') {
                continue;
            }

            $grouped[$date][] = $event;
        }

        return $grouped;
    }

    private function issueCount(array $bookings): int
    {
        $count = 0;

        foreach ($bookings as $booking) {
            $entryType = (string) ($booking['entry_type'] ?? 'work');
            $isIssue = ($entryType === 'work' && (trim((string) ($booking['start_time'] ?? '')) === '' || trim((string) ($booking['end_time'] ?? '')) === ''))
                || !empty($booking['needs_project_assignment']) || !empty($booking['booking_overlap']);

            if ($isIssue) {
                $count++;
            }
        }

        return $count;
    }

    private function monthTotals(array $days): array
    {
        $currentMonthDays = array_values(array_filter(
            $days,
            static fn (array $day): bool => (bool) ($day['is_current_month'] ?? false)
        ));

        return [
            'ok_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => $day['status'] === 'ok')),
            'issue_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => $day['status'] === 'issue')),
            'absence_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => (int) ($day['absence_count'] ?? 0) > 0)),
            'missing_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => (int) ($day['missing_count'] ?? 0) > 0)),
            'holiday_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => (bool) ($day['is_public_holiday'] ?? false))),
            'closure_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => (bool) ($day['is_company_closure'] ?? false))),
            'empty_days' => count(array_filter($currentMonthDays, static fn (array $day): bool => $day['status'] === 'empty')),
            'net_minutes' => array_sum(array_map(static fn (array $day): int => (int) ($day['net_minutes'] ?? 0), $currentMonthDays)),
        ];
    }

    private function absenceCounts(array $bookings): array
    {
        $counts = [
            'sick' => 0,
            'vacation' => 0,
            'holiday' => 0,
            'absent' => 0,
        ];

        foreach ($bookings as $booking) {
            $entryType = $this->semanticEntryType($booking);

            if (array_key_exists($entryType, $counts)) {
                $counts[$entryType]++;
            }
        }

        return $counts;
    }

    private function semanticEntryType(array $booking): string
    {
        $entryType = (string) ($booking['entry_type'] ?? '');

        if ($entryType === 'vacation' && (string) ($booking['absence_reason_code'] ?? '') === 'unpaid_leave') {
            return 'absent';
        }

        return $entryType;
    }

    private function missingUsers(string $date, array $bookedUserIds): array
    {
        if (!$this->shouldDeriveMissing($date)) {
            return [];
        }

        if ($this->calendarPolicyService instanceof CalendarPolicyProvider && !$this->calendarPolicyService->requiresTimeTracking($date)) {
            return [];
        }

        $bookedUserIds = array_flip(array_map('intval', $bookedUserIds));
        $missingUsers = [];

        foreach ($this->activeUserRows($date) as $user) {
            $userId = (int) ($user['id'] ?? 0);

            if ($userId <= 0
                || isset($bookedUserIds[$userId])
                || !$this->userWorkdayPolicy->isScheduledWorkday($user, $date)) {
                continue;
            }

            $missingUsers[] = [
                'user_id' => $userId,
                'user_name' => $this->userName($user),
                'employee_number' => $this->nullableTrimmed($user['employee_number'] ?? null),
                'email' => $this->nullableTrimmed($user['email'] ?? null),
            ];
        }

        return $missingUsers;
    }

    private function dayPolicy(string $date): array
    {
        if (!$this->calendarPolicyService instanceof CalendarPolicyProvider) {
            return [
                'date' => $date,
                'holiday_region' => '',
                'is_public_holiday' => false,
                'holiday_name' => null,
                'is_company_closure' => false,
                'closure_titles' => [],
                'closures' => [],
                'time_tracking_required' => true,
            ];
        }

        return $this->calendarPolicyService->dayPolicy($date);
    }

    private function activeUserRows(string $date): array
    {
        if ($this->activeUsers === null) {
            if (!$this->connection->tableExists('users')) {
                $this->activeUsers = [];
            } else {
                $timeTrackingSelect = $this->connection->columnExists('users', 'time_tracking_required')
                    ? 'COALESCE(time_tracking_required, 1)'
                    : '1';
                $workdaysSelect = $this->connection->columnExists('users', 'workdays_mask')
                    ? 'COALESCE(NULLIF(TRIM(workdays_mask), ""), "' . UserWorkdayPolicy::DEFAULT_MASK . '")'
                    : '"' . UserWorkdayPolicy::DEFAULT_MASK . '"';
                $this->activeUsers = $this->connection->fetchAll(
                    'SELECT id, employee_number, first_name, last_name, email, created_at,
                            ' . ($this->connection->columnExists('users','employment_start_date') ? 'employment_start_date' : 'NULL') . ' AS employment_start_date,
                            ' . $timeTrackingSelect . ' AS time_tracking_required,
                            ' . $workdaysSelect . ' AS workdays_mask
                     FROM users
                     WHERE COALESCE(is_deleted, 0) = 0
                       AND employment_status = "active"
                     ORDER BY id ASC'
                );
            }
        }

        try {
            $dayEnd = new DateTimeImmutable($date . ' 23:59:59');
        } catch (\Exception) {
            return [];
        }

        return array_values(array_filter(
            $this->activeUsers,
            static function (array $row) use ($dayEnd): bool {
                if ((int) ($row['time_tracking_required'] ?? 1) !== 1) {
                    return false;
                }

                if (!empty($row['employment_start_date'])) { return $dayEnd->format('Y-m-d') >= $row['employment_start_date']; }

                $createdAt = trim((string) ($row['created_at'] ?? ''));

                if ($createdAt !== '') {
                    try {
                        if (new DateTimeImmutable($createdAt) > $dayEnd) {
                            return false;
                        }
                    } catch (\Exception) {
                        return false;
                    }
                }

                return (int) ($row['id'] ?? 0) > 0;
            },
        ));
    }

    private function userName(array $user): string
    {
        $name = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));

        if ($name !== '') {
            return $name;
        }

        $email = $this->nullableTrimmed($user['email'] ?? null);

        if ($email !== null) {
            return $email;
        }

        return 'User #' . (int) ($user['id'] ?? 0);
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function shouldDeriveMissing(string $dateInput): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput) !== 1) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateInput);
        $errors = DateTimeImmutable::getLastErrors();

        if (!$date instanceof DateTimeImmutable
            || $date->format('Y-m-d') !== $dateInput
            || ($errors !== false && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0))) {
            return false;
        }

        $today = new DateTimeImmutable('today');

        return $date <= $today;
    }

    private function monthLabel(DateTimeImmutable $date): string
    {
        $months = [
            1 => 'Januar',
            2 => 'Februar',
            3 => 'Maerz',
            4 => 'April',
            5 => 'Mai',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'August',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Dezember',
        ];

        return $months[(int) $date->format('n')] . ' ' . $date->format('Y');
    }

    private function dateLabel(DateTimeImmutable $date): string
    {
        $weekdays = [
            1 => 'Montag',
            2 => 'Dienstag',
            3 => 'Mittwoch',
            4 => 'Donnerstag',
            5 => 'Freitag',
            6 => 'Samstag',
            7 => 'Sonntag',
        ];

        return $weekdays[(int) $date->format('N')] . ', ' . $date->format('d.m.Y');
    }
}
