<?php

declare(strict_types=1);

namespace App\Domain\Timesheets;

use InvalidArgumentException;

/** A model deduction is an accounting rule, never a fabricated break interval. */
final class AutomaticPauseCalculator
{
    public function allocate(array $entries, array $policy): array
    {
        $values = [];
        $base = $documented = 0;
        $calculator = new TimesheetCalculator();
        foreach ($entries as $entry) {
            if (empty($entry['start_time'])) { continue; }
            $value = $calculator->calculateDocumented($entry['work_date'], $entry['start_time'], $entry['end_time'], $entry['breaks'] ?? []);
            $values[(int) $entry['id']] = $value + ['modelled_break_minutes' => 0];
            if (empty($entry['end_time'])) { continue; }
            $base += $value['gross_minutes'];
            $documented += $value['break_minutes'];
        }
        // Stable gross-day thresholds: never re-evaluate a threshold after its own deduction.
        $required = match (true) {
            $base > 540 => max(45, (int) $policy['minimum_over_nine_minutes'], (int) $policy['minimum_over_six_minutes']),
            $base > 360 => max(30, (int) $policy['minimum_over_six_minutes']),
            default => 0,
        };
        $required += $base > 0 ? max(0, (int) ($policy['additional_minutes'] ?? 0)) : 0;
        $remaining = max(0, $required - $documented);
        // Prefer bookings containing core time. Deterministic order keeps replays stable.
        foreach ([true, false] as $insidePass) {
            foreach ($entries as $entry) {
                $id = (int) $entry['id'];
                if (!isset($values[$id])) { continue; }
                $available = $values[$id]['net_minutes'];
                $capacity = $insidePass ? min($available, max(0, (int) ($entry['model_inside_capacity'] ?? 0))) : $available;
                $take = min($remaining, $capacity);
                $values[$id]['modelled_break_minutes'] += $take;
                $values[$id]['break_minutes'] += $take;
                $values[$id]['net_minutes'] -= $take;
                $remaining -= $take;
            }
        }
        if ($remaining > 0) {
            throw new InvalidArgumentException('Der Modellabzug ist laenger als die abgeschlossene Arbeitszeit. Bitte das Pausenmodell pruefen.');
        }
        return $values;
    }
}
