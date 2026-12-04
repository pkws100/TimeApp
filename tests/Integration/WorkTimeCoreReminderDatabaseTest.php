<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Push\PushSettingsService;
use App\Domain\WorkTime\WorkTimeCoreReminderService;
use App\Domain\WorkTime\WorkTimePolicyService;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\MariaDbTestCase;

final class WorkTimeCoreReminderDatabaseTest extends MariaDbTestCase
{
    public function testStartUsesFirstWindowAndRechecksNewlyRecordedWork(): void
    {
        [$user, $service] = $this->employee([1 => [
            ['start' => '15:00', 'end' => '17:00'],
            ['start' => '12:00', 'end' => '14:00'],
        ]]);
        self::assertSame([], $service->due($this->berlin('2026-05-11 09:00')));
        self::assertSame([], $service->due($this->berlin('2026-05-11 12:29:59')));
        self::assertSame([], $service->due($this->berlin('2026-05-11 17:00')));

        $now = $this->berlin('2026-05-11 12:30');
        $due = $service->due($now);
        self::assertCount(1, $due);
        self::assertSame(WorkTimeCoreReminderService::START, $due[0]['type']);
        self::assertSame('2026-05-11T12:30:00+02:00', $due[0]['due_at']);
        self::assertNull($due[0]['timesheet_id']);
        self::assertTrue($service->isCurrent($this->event($due[0]), $due[0], $now));

        $this->booking($user, '2026-05-11', '12:05:00');
        self::assertFalse($service->isCurrent($this->event($due[0]), $due[0], $now));
        self::assertSame([], $service->due($now));
    }

    public function testEndUsesLastWindowAndRequiresTheSameOpenBooking(): void
    {
        [$user, $service] = $this->employee([1 => [
            ['start' => '12:00', 'end' => '14:00'],
            ['start' => '15:00', 'end' => '17:00'],
        ]]);
        $entry = $this->booking($user, '2026-05-11', '11:45:00');
        self::assertSame([], $service->due($this->berlin('2026-05-11 14:30')));
        self::assertSame([], $service->due($this->berlin('2026-05-11 17:29:59')));

        $now = $this->berlin('2026-05-11 17:30');
        $due = $service->due($now);
        self::assertCount(1, $due);
        self::assertSame(WorkTimeCoreReminderService::END, $due[0]['type']);
        self::assertSame($entry, $due[0]['timesheet_id']);
        self::assertTrue($service->isCurrent($this->event($due[0]), $due[0], $now));

        $this->connection()->execute('UPDATE timesheets SET end_time = "17:25:00" WHERE id = :id', ['id' => $entry]);
        // A newly stamped overtime session did not run through the scheduled end.
        $this->booking($user, '2026-05-11', '17:25:00');
        self::assertFalse($service->isCurrent($this->event($due[0]), $due[0], $now));
        self::assertSame([], $service->due($now));
    }

    public function testExpiredPreviousBookingDoesNotSuppressStartWithoutDocumentedOverlap(): void
    {
        [$user, $service] = $this->employee([2 => [['start' => '12:00', 'end' => '17:00']]]);
        $previousEntry = $this->booking($user, '2026-05-11', '12:15:00');
        $now = $this->berlin('2026-05-12 12:30');
        self::assertCount(1, $service->due($now));

        $this->connection()->execute('UPDATE timesheets SET end_time = "12:05:00" WHERE id = :id', ['id' => $previousEntry]);
        self::assertSame([], $service->due($now));
    }

    public function testNightShiftUsesThePlannedStartDateOnBothSidesOfMidnight(): void
    {
        [$user, $service] = $this->employee([1 => [['start' => '23:45', 'end' => '02:00']]], '1');
        self::assertSame([], $service->due($this->berlin('2026-05-12 00:14:59')));

        $start = $service->due($this->berlin('2026-05-12 00:15'));
        self::assertCount(1, $start);
        self::assertSame('2026-05-11', $start[0]['work_date']);
        self::assertSame('2026-05-12T00:15:00+02:00', $start[0]['due_at']);

        $entry = $this->booking($user, '2026-05-12', '00:20:00');
        self::assertSame([], $service->due($this->berlin('2026-05-12 00:30')));
        self::assertSame([], $service->due($this->berlin('2026-05-12 02:29:59')));

        $end = $service->due($this->berlin('2026-05-12 02:30'));
        self::assertCount(1, $end);
        self::assertSame(WorkTimeCoreReminderService::END, $end[0]['type']);
        self::assertSame($entry, $end[0]['timesheet_id']);
        self::assertSame('2026-05-11', $end[0]['work_date']);
        self::assertSame([], $service->due($this->berlin('2026-05-13 00:20')));
    }

    public function testOnlyTheMainPushSwitchAppliesAndEligibilityIsCheckedAgain(): void
    {
        [$user, $service] = $this->employee([1 => [['start' => '12:00', 'end' => '17:00']]]);
        $now = $this->berlin('2026-05-11 12:30');
        $due = $service->due($now);
        self::assertCount(1, $due, 'the old global reminder is disabled in this fixture');
        $event = $this->event($due[0]);

        $this->connection()->execute('UPDATE push_settings SET enabled = 0 WHERE id = 1');
        self::assertFalse($service->isCurrent($event, $due[0], $now));
        $this->connection()->execute('UPDATE push_settings SET enabled = 1 WHERE id = 1');

        $this->connection()->execute('UPDATE roles SET is_deleted = 1 WHERE slug = "test-core-reminders"');
        self::assertFalse($service->isCurrent($event, $due[0], $now));
        $this->connection()->execute('UPDATE roles SET is_deleted = 0 WHERE slug = "test-core-reminders"');

        $this->connection()->execute('UPDATE push_subscriptions SET is_enabled = 0 WHERE user_id = :user', ['user' => $user]);
        self::assertFalse($service->isCurrent($event, $due[0], $now));
        $this->connection()->execute('UPDATE push_subscriptions SET is_enabled = 1 WHERE user_id = :user', ['user' => $user]);

        $this->connection()->execute('UPDATE users SET core_start_reminder_minutes = 45 WHERE id = :user', ['user' => $user]);
        self::assertFalse($service->isCurrent($event, $due[0], $now));
        self::assertCount(1, $service->due($this->berlin('2026-05-11 12:45')));
    }

    public function testEmployeeAndCalendarRulesSuppressReminders(): void
    {
        [$user, $service] = $this->employee([1 => [['start' => '12:00', 'end' => '17:00']]]);
        $now = $this->berlin('2026-05-11 12:30');
        $due = $service->due($now);
        self::assertCount(1, $due);
        $event = $this->event($due[0]);

        $this->connection()->execute('UPDATE users SET employment_start_date = "2026-05-12" WHERE id = :user', ['user' => $user]);
        self::assertSame([], $service->due($now));
        $this->connection()->execute('UPDATE users SET employment_start_date = NULL, time_tracking_required = 0 WHERE id = :user', ['user' => $user]);
        self::assertSame([], $service->due($now));
        $this->connection()->execute('UPDATE users SET time_tracking_required = 1 WHERE id = :user', ['user' => $user]);

        $absence = $this->booking($user, '2026-05-11', null, 'vacation');
        self::assertFalse($service->isCurrent($event, $due[0], $now));
        $this->connection()->execute('UPDATE timesheets SET is_deleted = 1 WHERE id = :id', ['id' => $absence]);
        self::assertTrue($service->isCurrent($event, $due[0], $now));

        $this->connection()->execute(
            'INSERT INTO company_closures (title, date_from, date_to, year, is_deleted, created_at, updated_at)
             VALUES ("Betriebsferien", "2026-05-11", "2026-05-11", 2026, 0, NOW(), NOW())',
        );
        self::assertFalse($service->isCurrent($event, $due[0], $now));
    }

    public function testDaylightSavingDelayUsesElapsedMinutes(): void
    {
        [, $service] = $this->employee([7 => [['start' => '01:45', 'end' => '04:00']]], '7');
        self::assertSame([], $service->due($this->berlin('2026-03-29 03:14:59')));
        $due = $service->due($this->berlin('2026-03-29 03:15'));
        self::assertCount(1, $due);
        self::assertSame('2026-03-29T01:45:00+01:00', $due[0]['boundary_at']);
        self::assertSame('2026-03-29T03:15:00+02:00', $due[0]['due_at']);
    }

    private function employee(array $windows, string $workdays = '1,2,3,4,5'): array
    {
        $connection = $this->connection();
        $user = $this->createUser(['workdays_mask' => $workdays]);
        $connection->execute(
            'UPDATE users SET core_start_reminder_minutes = 30, core_end_reminder_minutes = 30 WHERE id = :id',
            ['id' => $user],
        );
        $connection->execute(
            'INSERT INTO roles (slug, name, is_system_role, created_at, updated_at)
             VALUES ("test-core-reminders", "Core reminders", 0, NOW(), NOW())',
        );
        $role = $connection->lastInsertId();
        $connection->execute('INSERT INTO permissions (code, label, scope, created_at) VALUES ("push.receive", "Push", "app", NOW())');
        $permission = $connection->lastInsertId();
        $connection->execute(
            'INSERT INTO role_permissions (role_id, permission_id) VALUES (:role, :permission)',
            ['role' => $role, 'permission' => $permission],
        );
        $connection->execute('INSERT INTO user_roles (user_id, role_id) VALUES (:user, :role)', ['user' => $user, 'role' => $role]);
        $endpoint = 'https://push.example.test/' . $user;
        $connection->execute(
            'INSERT INTO push_subscriptions (
                user_id, endpoint_hash, endpoint, public_key, auth_token, content_encoding,
                permission_status, is_enabled, last_seen_at, created_at, updated_at
             ) VALUES (:user, :hash, :endpoint, "test-key", "test-token", "aes128gcm", "granted", 1, NOW(), NOW(), NOW())',
            ['user' => $user, 'hash' => hash('sha256', $endpoint), 'endpoint' => $endpoint],
        );
        $settings = new PushSettingsService($connection);
        $settings->save(['enabled' => '1']);
        $policies = new WorkTimePolicyService($connection, true);
        $template = $policies->createTemplate(['name' => 'Test shift', 'policy' => ['windows' => $windows, 'checkout_mode' => 'manual']], $user);
        $assignment = $policies->assign([
            'user_id' => $user,
            'policy_version_id' => $template['version']['id'],
            'effective_from' => $this->berlin('tomorrow')->format('Y-m-d'),
        ], $user);
        // Anchor only this synthetic fixture to stable dates for overnight and DST checks.
        $connection->execute(
            'UPDATE employee_work_time_assignments SET effective_from = "2026-03-01" WHERE id = :id',
            ['id' => $assignment['id']],
        );

        return [$user, new WorkTimeCoreReminderService($connection, $policies, $settings)];
    }

    private function booking(int $user, string $workDate, ?string $start, string $type = 'work'): int
    {
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, entry_type, start_time, created_at, updated_at)
             VALUES (:user, :day, :type, :start, NOW(), NOW())',
            ['user' => $user, 'day' => $workDate, 'type' => $type, 'start' => $start],
        );

        return $this->connection()->lastInsertId();
    }

    private function event(array $reminder): array
    {
        return [
            ...$reminder,
            'event_type' => $reminder['type'],
            'channel' => 'push',
            'recipient_user_id' => $reminder['employee_user_id'],
        ];
    }

    private function berlin(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin'));
    }
}
