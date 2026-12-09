<?php

declare(strict_types=1);

use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Infrastructure\Database\DatabaseConnection;

return static function (DatabaseConnection $connection, int $adminId, string $passwordHash): array {
    // March 2025 has 21 weekdays without a weekday public holiday.
    $month = new DateTimeImmutable('2025-03-01', new DateTimeZone('Europe/Berlin'));
    $cutovers = new EmployeeAccountCutoverService($connection, new AccountJournalService($connection));
    $result = ['month' => $month->format('Y-m')];
    foreach (['deduction' => 'Lohnabzug', 'payout' => 'Lohnzahlung', 'blocker' => 'Lohnklärung'] as $name => $label) {
        $connection->execute(
            'INSERT INTO users (employee_number,first_name,last_name,email,password_hash,employment_status,
                 target_hours_month,target_hours_mode,target_hours_week,workdays_mask,time_tracking_required,
                 employment_start_date,created_at,updated_at,is_deleted)
             VALUES (:number,"UI",:name,:email,:password,"active",168,"week",40,"1,2,3,4,5",1,:start,NOW(),NOW(),0)',
            [
                'number' => 'UI-PAYROLL-' . strtoupper($name),
                'name' => $label,
                'email' => 'ui-payroll-' . $name . '@example.test',
                'password' => $passwordHash,
                'start' => $month->format('Y-m-d'),
            ],
        );
        $userId = $connection->lastInsertId();
        $result[$name] = $userId;
        $cutovers->finalize([
            'user_id' => $userId,
            'effective_from' => $month->format('Y-m-d'),
            'opening_time_balance' => '0:00',
            'leave_year' => 2025,
            'annual_leave_entitlement_days' => 30,
            'opening_remaining_leave_days' => 30,
        ], $adminId);

        $workday = 0;
        for ($date = $month; $date->format('Y-m') === $result['month']; $date = $date->modify('+1 day')) {
            if ((int) $date->format('N') > 5) {
                continue;
            }
            ++$workday;
            [$end, $gross, $pause] = match (true) {
                $name === 'deduction' && $workday <= 3 => ['10:00:00', 120, 0],
                $name === 'payout' && $workday <= 6 => ['18:45:00', 645, 45],
                $name === 'blocker' && $workday === 1 => [null, 0, 0],
                default => ['16:30:00', 510, 30],
            };
            $connection->execute(
                'INSERT INTO timesheets (user_id,work_date,start_time,end_time,entry_type,source,
                     gross_minutes,break_minutes,net_minutes,created_by_user_id)
                 VALUES (:employee,:work_date,"08:00:00",:end_time,"work","admin",:gross,:pause,:net,:actor)',
                [
                    'employee' => $userId,
                    'work_date' => $date->format('Y-m-d'),
                    'end_time' => $end,
                    'gross' => $gross,
                    'pause' => $pause,
                    'net' => $gross - $pause,
                    'actor' => $adminId,
                ],
            );
            if ($end === null) {
                $result['blocker_date'] = $date->format('Y-m-d');
            }
        }
    }

    return $result;
};
