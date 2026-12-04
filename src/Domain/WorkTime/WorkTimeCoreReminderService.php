<?php

declare(strict_types=1);

namespace App\Domain\WorkTime;

use App\Domain\Calendar\CalendarPolicyProvider;
use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\Push\PushSettingsService;
use App\Domain\Timesheets\LiveWorkSession;
use App\Domain\Users\UserWorkdayPolicy;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class WorkTimeCoreReminderService
{
    public const START = 'work_time_core_start_reminder';
    public const END = 'work_time_core_end_reminder';

    private DateTimeZone $zone;
    private ?bool $schemaAvailable = null;
    private UserWorkdayPolicy $workdays;

    public function __construct(
        private DatabaseConnection $connection,
        private WorkTimePolicyService $policies,
        private PushSettingsService $pushSettings,
        private ?CalendarPolicyProvider $calendar = null,
        ?UserWorkdayPolicy $workdays = null,
    ) {
        $this->zone = new DateTimeZone('Europe/Berlin');
        $this->workdays = $workdays ?? new UserWorkdayPolicy();
    }

    public function due(DateTimeImmutable $now): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $now = $now->setTimezone($this->zone);
        $calendar = $this->calendar ?? new CalendarPolicyService($this->connection);
        $reminders = [];
        foreach ($this->eligibleUsers() as $user) {
            array_push($reminders, ...$this->remindersFor($user, $now, $this->policies, $calendar));
        }

        return $reminders;
    }

    public function isCurrent(array $event, array $payload, DateTimeImmutable $now): bool
    {
        $type = $event['event_type'] ?? null;
        $employeeId = (int) ($event['employee_user_id'] ?? 0);
        if (!in_array($type, [self::START, self::END], true) || ($event['channel'] ?? '') !== 'push'
            || $employeeId <= 0 || (int) ($event['recipient_user_id'] ?? 0) !== $employeeId || !$this->enabled()) {
            return false;
        }

        $user = $this->eligibleUsers($employeeId)[0] ?? null;
        if ($user === null) {
            return false;
        }

        // A worker can have read the cached schedule before an administrator changed the assignment.
        $policies = new WorkTimePolicyService($this->connection, $this->policies->enabled());
        $calendar = $this->calendar ?? new CalendarPolicyService($this->connection);
        $now = $now->setTimezone($this->zone);
        foreach ($this->remindersFor($user, $now, $policies, $calendar, $type) as $candidate) {
            if ($candidate['timesheet_id'] === (isset($event['timesheet_id']) ? (int) $event['timesheet_id'] : null)
                && $candidate['policy_version_id'] === (int) ($event['policy_version_id'] ?? 0)
                && $candidate['assignment_id'] === (int) ($payload['assignment_id'] ?? 0)
                && $candidate['work_date'] === ($payload['work_date'] ?? null)
                && $candidate['due_at'] === ($payload['due_at'] ?? null)
                && $candidate['boundary_at'] === ($payload['boundary_at'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function enabled(): bool
    {
        return $this->policies->enabled()
            && ($this->schemaAvailable ??= $this->connection->columnExists('users', 'core_start_reminder_minutes')
                && $this->connection->columnExists('users', 'core_end_reminder_minutes'))
            && $this->pushSettings->current()['enabled'];
    }

    private function eligibleUsers(?int $employeeId = null): array
    {
        $scope = $employeeId === null ? '' : ' AND u.id = :employee';

        return $this->connection->fetchAll(
            'SELECT u.id, u.workdays_mask, u.employment_start_date, u.core_start_reminder_minutes, u.core_end_reminder_minutes
             FROM users u
             WHERE u.employment_status = "active" AND COALESCE(u.is_deleted, 0) = 0 AND u.time_tracking_required = 1
               AND (u.core_start_reminder_minutes IS NOT NULL OR u.core_end_reminder_minutes IS NOT NULL)
               AND EXISTS (SELECT 1 FROM push_subscriptions s WHERE s.user_id = u.id AND s.is_enabled = 1)
               AND EXISTS (
                   SELECT 1 FROM user_roles ur
                   JOIN roles r ON r.id = ur.role_id AND COALESCE(r.is_deleted, 0) = 0
                   JOIN role_permissions rp ON rp.role_id = r.id
                   JOIN permissions p ON p.id = rp.permission_id AND p.code IN ("push.receive", "*")
                   WHERE ur.user_id = u.id
               )' . $scope . ' ORDER BY u.id',
            $employeeId === null ? [] : ['employee' => $employeeId],
        );
    }

    private function remindersFor(
        array $user,
        DateTimeImmutable $now,
        WorkTimePolicyService $policies,
        CalendarPolicyProvider $calendar,
        ?string $onlyType = null,
    ): array {
        $reminders = [];
        if ($onlyType !== self::END && $user['core_start_reminder_minutes'] !== null) {
            foreach ([$now->modify('-1 day'), $now] as $day) {
                $candidate = $this->startReminder($user, $day->format('Y-m-d'), $now, $policies, $calendar);
                if ($candidate !== null) {
                    $reminders[] = $candidate;
                }
            }
        }

        if ($onlyType !== self::START && $user['core_end_reminder_minutes'] !== null) {
            $candidate = $this->endReminder($user, $now, $policies, $calendar);
            if ($candidate !== null) {
                $reminders[] = $candidate;
            }
        }

        return $reminders;
    }

    private function startReminder(
        array $user,
        string $workDate,
        DateTimeImmutable $now,
        WorkTimePolicyService $policies,
        CalendarPolicyProvider $calendar,
    ): ?array {
        $employeeId = (int) $user['id'];
        $policy = $policies->policyFor($employeeId, $workDate);
        $bounds = $this->dayBounds($policy, $workDate);
        if ($bounds === null) {
            return null;
        }

        [$start, $end] = $bounds;
        $due = $this->addMinutes($start, (int) $user['core_start_reminder_minutes']);
        if ($due > $now || $now >= $end || $due->getTimestamp() < (int) ($policy['live_from_unix'] ?? 0)
            || !$this->isWorkday($user, $workDate, $calendar) || $this->hasBookingForStart($employeeId, $start, $now)) {
            return null;
        }

        return $this->reminder(self::START, $employeeId, $policy, $workDate, $due, $start);
    }

    private function endReminder(
        array $user,
        DateTimeImmutable $now,
        WorkTimePolicyService $policies,
        CalendarPolicyProvider $calendar,
    ): ?array {
        $employeeId = (int) $user['id'];
        $stampDate = $now->format('Y-m-d');
        $open = $this->connection->fetchAll(
            'SELECT t.id, t.work_date, t.start_time FROM timesheets t
             WHERE t.user_id = :employee AND ' . LiveWorkSession::isOpenSql('t') . '
               AND ' . LiveWorkSession::overlapsStampSql('t') . '
               AND TIMESTAMP(t.work_date, t.start_time) <= :now LIMIT 2',
            ['employee' => $employeeId, 'live_reference_date' => $stampDate, 'now' => $now->format('Y-m-d H:i:s')]
                + LiveWorkSession::stampBindings($stampDate, $now->format('H:i:s')),
        );
        if (count($open) !== 1) {
            return null;
        }

        $entry = $open[0];
        $workDate = (string) $entry['work_date'];
        try {
            $startedAt = WorkTimeLocalTime::parse($workDate . ' ' . $entry['start_time']);
            $previous = $startedAt->modify('-1 day')->format('Y-m-d');
            $previousPolicy = $policies->policyFor($employeeId, $previous);
            $carriedEnd = WorkTimeEventWindows::carriedWindowEnd($previousPolicy, $startedAt);
        } catch (InvalidArgumentException) {
            // Ambiguous wall-clock bookings cannot establish a current shift.
            return null;
        }
        if ($carriedEnd !== null) {
            $workDate = $previous;
        }

        $policy = $carriedEnd === null ? $policies->policyFor($employeeId, $workDate) : $previousPolicy;
        $bounds = $this->dayBounds($policy, $workDate);
        if ($bounds === null) {
            return null;
        }

        [, $end] = $bounds;
        $due = $this->addMinutes($end, (int) $user['core_end_reminder_minutes']);
        if ($startedAt >= $end || $due > $now || $startedAt->getTimestamp() < (int) ($policy['live_from_unix'] ?? 0)
            || !$this->isWorkday($user, $workDate, $calendar) || $this->hasFullDayAbsence($employeeId, $workDate)) {
            return null;
        }

        return $this->reminder(self::END, $employeeId, $policy, $workDate, $due, $end, (int) $entry['id']);
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable}|null */
    private function dayBounds(?array $policy, string $workDate): ?array
    {
        $day = new DateTimeImmutable($workDate, $this->zone);
        $windows = $policy['windows'][(int) $day->format('N')] ?? [];
        if ($windows === []) {
            return null;
        }

        $starts = [];
        $ends = [];
        foreach ($windows as $window) {
            $starts[] = $workDate . ' ' . $window['start'] . ':00';
            $endDate = $window['end'] <= $window['start'] ? $day->modify('+1 day')->format('Y-m-d') : $workDate;
            $ends[] = $endDate . ' ' . $window['end'] . ':00';
        }

        try {
            return [WorkTimeLocalTime::parse(min($starts)), WorkTimeLocalTime::parse(max($ends))];
        } catch (InvalidArgumentException) {
            // Do not guess a reminder time for a missing or ambiguous clock boundary.
            return null;
        }
    }

    private function addMinutes(DateTimeImmutable $time, int $minutes): DateTimeImmutable
    {
        return $time->setTimestamp($time->getTimestamp() + $minutes * 60);
    }

    private function isWorkday(array $user, string $workDate, CalendarPolicyProvider $calendar): bool
    {
        return $this->workdays->isScheduledWorkday($user, $workDate) && $calendar->requiresTimeTracking($workDate);
    }

    private function hasFullDayAbsence(int $employeeId, string $workDate): bool
    {
        return (bool) $this->connection->fetchColumn(
            'SELECT 1 FROM timesheets
             WHERE user_id = :employee AND work_date = :day AND COALESCE(is_deleted, 0) = 0
               AND entry_type IN ("sick", "vacation", "holiday", "absent") LIMIT 1',
            ['employee' => $employeeId, 'day' => $workDate],
        );
    }

    private function hasBookingForStart(int $employeeId, DateTimeImmutable $plannedStart, DateTimeImmutable $now): bool
    {
        $workDate = $plannedStart->format('Y-m-d');
        if ($this->hasFullDayAbsence($employeeId, $workDate)) {
            return true;
        }

        // A night shift may start after midnight or already be covered by a
        // booking started on the preceding date. Count only real work intervals.
        $plannedAt = $plannedStart->format('Y-m-d H:i:s');

        return (bool) $this->connection->fetchColumn(
            'SELECT 1 FROM timesheets t
             WHERE t.user_id = :employee AND COALESCE(t.is_deleted, 0) = 0
               AND t.work_date BETWEEN :day_before_plan AND :stamp_date
               AND t.entry_type = "work" AND t.start_time IS NOT NULL
               AND TIMESTAMP(t.work_date, t.start_time) <= :stamp_at
               AND (
                   t.work_date = :work_date OR TIMESTAMP(t.work_date, t.start_time) >= :plan_start
                   OR (t.end_time IS NULL AND ' . LiveWorkSession::possibleEndSql('t') . ' > :live_end_after)
                   OR CASE
                       WHEN t.end_time < t.start_time THEN TIMESTAMP(DATE_ADD(t.work_date, INTERVAL 1 DAY), t.end_time)
                       ELSE TIMESTAMP(t.work_date, t.end_time)
                   END > :plan_overlap
               ) AND ' . LiveWorkSession::isCurrentSql('t.user_id', 't.work_date') . ' LIMIT 1',
            [
                'employee' => $employeeId,
                'day_before_plan' => $plannedStart->modify('-1 day')->format('Y-m-d'),
                'stamp_date' => $now->format('Y-m-d'),
                'stamp_at' => $now->format('Y-m-d H:i:s'),
                'work_date' => $workDate,
                'plan_start' => $plannedAt,
                'plan_overlap' => $plannedAt,
                'live_end_after' => $now->format('Y-m-d H:i:s'),
                'live_reference_date' => LiveWorkSession::referenceDate(now: $now),
            ],
        );
    }

    private function reminder(
        string $type,
        int $employeeId,
        array $policy,
        string $workDate,
        DateTimeImmutable $due,
        DateTimeImmutable $boundary,
        ?int $timesheetId = null,
    ): array {
        return [
            'type' => $type,
            'employee_user_id' => $employeeId,
            'timesheet_id' => $timesheetId,
            'policy_version_id' => (int) $policy['policy_version_id'],
            'assignment_id' => (int) $policy['assignment_id'],
            'work_date' => $workDate,
            'due_at' => $due->format(DATE_ATOM),
            'boundary_at' => $boundary->format(DATE_ATOM),
        ];
    }
}
