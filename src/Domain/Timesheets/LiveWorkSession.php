<?php

declare(strict_types=1);

namespace App\Domain\Timesheets;

use DateTimeImmutable;
use DateTimeZone;

final class LiveWorkSession
{
    public static function referenceDate(?string $workDate = null, ?DateTimeImmutable $now = null): string
    {
        $berlin = new DateTimeZone('Europe/Berlin');
        $today = ($now ?? new DateTimeImmutable('now', $berlin))->setTimezone($berlin)->format('Y-m-d');

        return $workDate === null ? $today : min($workDate, $today);
    }

    /** The caller binds live_reference_date and supplies trusted SQL identifiers. */
    public static function isCurrentSql(string $userColumn, string $dateColumn): string
    {
        return "NOT EXISTS (
            SELECT 1 FROM employee_account_cutovers AS live_cutover
            WHERE live_cutover.active_final_user_id = {$userColumn}
              AND live_cutover.user_id = {$userColumn}
              AND live_cutover.status = 'final'
              AND live_cutover.effective_from <= :live_reference_date
              AND {$dateColumn} < live_cutover.effective_from
        )";
    }

    public static function isOpenSql(string $alias): string
    {
        return "{$alias}.entry_type = 'work'
            AND {$alias}.start_time IS NOT NULL
            AND {$alias}.end_time IS NULL
            AND COALESCE({$alias}.is_deleted, 0) = 0
            AND " . self::isCurrentSql("{$alias}.user_id", "{$alias}.work_date");
    }

    /**
     * An unfinished booking can still cover a stamp on its start day or before the
     * same local clock time the next day. Within the stored model, a later end
     * cannot represent that booking. Its missing end remains available for review.
     */
    public static function overlapsStampSql(string $alias): string
    {
        return "({$alias}.work_date BETWEEN :stamp_previous_day AND :stamp_day
            AND " . self::possibleEndSql($alias) . " > :stamp_at)";
    }

    public static function possibleEndSql(string $alias): string
    {
        return "TIMESTAMP(DATE_ADD({$alias}.work_date, INTERVAL 1 DAY), {$alias}.start_time)";
    }

    /** @return array{stamp_previous_day:string,stamp_day:string,stamp_at:string} */
    public static function stampBindings(string $day, string $time): array
    {
        return [
            'stamp_previous_day' => (new DateTimeImmutable($day, new DateTimeZone('Europe/Berlin')))->modify('-1 day')->format('Y-m-d'),
            'stamp_day' => $day,
            'stamp_at' => $day . ' ' . (strlen($time) === 5 ? $time . ':00' : $time),
        ];
    }
}
