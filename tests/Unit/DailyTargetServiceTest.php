<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\TimeAccounts\DailyTargetService;
use App\Infrastructure\Database\DatabaseConnection;
use PHPUnit\Framework\TestCase;

final class DailyTargetServiceTest extends TestCase
{
    public function testMonthlyTargetIsDistributedInDeterministicIntegerMinutes(): void
    {
        $service = new DailyTargetService(new CalendarPolicyService(new DatabaseConnection([])));
        $days = $service->breakdown([
            'id' => 7,
            'target_hours_mode' => 'month',
            'target_hours_month' => 160,
            'workdays_mask' => '1,2,3,4,5',
        ], '2026-06-01', '2026-06-30');

        self::assertSame(9600, array_sum(array_column($days, 'contract_minutes')));
        self::assertSame($days, $service->breakdown([
            'id' => 7,
            'target_hours_mode' => 'month',
            'target_hours_month' => 160,
            'workdays_mask' => '1,2,3,4,5',
        ], '2026-06-01', '2026-06-30'));
    }

    public function testIndividualWorkdaysControlDailyTarget(): void
    {
        $service = new DailyTargetService(new CalendarPolicyService(new DatabaseConnection([])));
        $user = [
            'id' => 8,
            'target_hours_mode' => 'week',
            'target_hours_week' => 24,
            'workdays_mask' => '2,3,4',
        ];

        self::assertSame(0, $service->effectiveTargetForDate($user, '2026-05-11'));
        self::assertSame(480, $service->effectiveTargetForDate($user, '2026-05-12'));
    }

    public function testEmploymentStartRemovesOnlyEarlierTargetsAndChangesTheCacheKey(): void
    {
        $service=new DailyTargetService(new CalendarPolicyService(new DatabaseConnection([])));
        $user=['id'=>8,'target_hours_mode'=>'month','target_hours_month'=>160,'workdays_mask'=>'1,2,3,4,5'];
        $original=$service->breakdown($user,'2026-06-01','2026-06-30');
        $user['employment_start_date']='2026-06-16';
        $days=$service->breakdown($user,'2026-06-01','2026-06-30');
        self::assertSame(0,$days['2026-06-15']['effective_minutes']);
        self::assertFalse($days['2026-06-15']['is_workday']);
        self::assertSame($original['2026-06-16']['contract_minutes'],$days['2026-06-16']['contract_minutes']);
        self::assertLessThan(9600,array_sum(array_column($days,'contract_minutes')));
        $user['employment_start_date']='2026-12-01';
        self::assertSame(0,$service->stats($user,'2026-11-01','2026-11-30')['effective_target_minutes']);
    }
}
