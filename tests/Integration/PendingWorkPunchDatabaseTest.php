<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Timesheets\PendingWorkPunchService;
use Tests\Support\MariaDbTestCase;

final class PendingWorkPunchDatabaseTest extends MariaDbTestCase
{
    public function testRetryReturnsTheFirstReceiptWithoutCreatingATimesheet(): void
    {
        $employee = $this->createUser();
        $otherEmployee = $this->createUser();
        $project = $this->createProject();
        $punches = new PendingWorkPunchService($this->connection());

        $first = $punches->record($employee, 'once', 'app', 'check_in', '2026-12-01T08:13', $project);
        self::assertSame('2026-12-01 08:13:00', $first['stamp_at']);
        self::assertNull($first['stamp_utc']);
        self::assertSame($project, $first['project_id']);
        self::assertSame($first, $punches->record($employee, 'once', 'app', 'check_out', '2026-12-01 16:00:00'));
        self::assertSame($first, $punches->find($employee, 'once', 'app'));
        self::assertNull($punches->find($otherEmployee, 'once', 'app'));

        $terminal = $punches->record($employee, 'once', 'terminal', 'undetermined', '2026-12-01T08:13:30+01:00');
        self::assertNotSame($first['id'], $terminal['id']);
        self::assertSame('2026-12-01 08:13:30', $terminal['stamp_at']);
        self::assertSame('2026-12-01 07:13:30', $terminal['stamp_utc']);
        self::assertSame(2, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM pending_work_punches'));
        self::assertSame(0, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM timesheets'));
    }

    public function testAdminFiltersUseBerlinDateAndRetainBothInstantsInRepeatedHour(): void
    {
        $employee = $this->createUser();
        $otherEmployee = $this->createUser();
        $punches = new PendingWorkPunchService($this->connection());

        $first = $punches->record($employee, 'first-hour', 'terminal', 'undetermined', '2026-10-25T02:30:00+02:00');
        $second = $punches->record($employee, 'second-hour', 'terminal', 'undetermined', '2026-10-25T02:30:00+01:00');
        $punches->record($employee, 'next-day', 'app', 'check_in', '2026-10-26T00:00:00+01:00');
        $punches->record($otherEmployee, 'same-day', 'app', 'check_out', '2026-10-25T20:00');

        $page = $punches->page(['user_id' => $employee, 'date_from' => '2026-10-25', 'date_to' => '2026-10-25']);
        self::assertSame(2, $page['total']);
        self::assertSame([$second['id'], $first['id']], array_column($page['items'], 'id'));
        self::assertSame(['2026-10-25 02:30:00', '2026-10-25 02:30:00'], array_column($page['items'], 'stamp_at'));
        self::assertSame(['2026-10-25 01:30:00', '2026-10-25 00:30:00'], array_column($page['items'], 'stamp_utc'));
    }
}
