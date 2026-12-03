<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Timesheets\AutomaticPauseCalculator;
use App\Domain\Timesheets\PauseAssessmentCalculator;
use App\Domain\WorkTime\WorkTimeWindowCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AutomaticPauseCalculatorTest extends TestCase
{
    private function policy(): array
    {
        return ['capture_mode' => 'automatic', 'minimum_over_six_minutes' => 45, 'minimum_over_nine_minutes' => 60, 'additional_minutes' => 0];
    }

    private function entry(int $id, string $start, ?string $end, array $breaks = []): array
    {
        return ['id' => $id, 'work_date' => '2026-11-02', 'start_time' => $start, 'end_time' => $end, 'breaks' => $breaks];
    }

    public function testStableGrossThresholdsAndNoFictionalEvidence(): void
    {
        foreach (['14:00' => 0, '14:01' => 45, '17:00' => 45, '17:01' => 60] as $end => $minutes) {
            $entry = $this->entry(1, '08:00', $end);
            $result = (new AutomaticPauseCalculator())->allocate([$entry], $this->policy())[1];
            self::assertSame($minutes, $result['modelled_break_minutes']);
            self::assertSame($result['gross_minutes'] - $minutes, $result['net_minutes']);
            $assessment = (new PauseAssessmentCalculator())->assess([$entry + $result], $this->policy());
            self::assertSame(0, $assessment['documented_break_minutes']);
            self::assertSame($minutes, $assessment['modelled_break_minutes']);
            self::assertSame($result['net_minutes'], $assessment['actual_work_minutes']);
        }
    }

    public function testMultipleBookingsDeductOnceAndDocumentedPausesOffsetModel(): void
    {
        $entries = [$this->entry(1, '08:00', '12:00'), $this->entry(2, '12:00', '16:00')];
        $calculator = new AutomaticPauseCalculator();
        self::assertSame(45, array_sum(array_column($calculator->allocate($entries, $this->policy()), 'modelled_break_minutes')));
        $entries[1]['breaks'] = [['duration_minutes' => 30]];
        $result = $calculator->allocate($entries, $this->policy());
        self::assertSame(15, array_sum(array_column($result, 'modelled_break_minutes')));
        self::assertSame(45, array_sum(array_column($result, 'break_minutes')));
        $entries[1]['breaks'] = [['duration_minutes' => 60]];
        self::assertSame(0, array_sum(array_column($calculator->allocate($entries, $this->policy()), 'modelled_break_minutes')));
        self::assertSame(0, $calculator->allocate([$this->entry(3, '08:00', null)], $this->policy())[3]['modelled_break_minutes']);
        self::assertSame(45, $calculator->allocate([$this->entry(4, '22:00', '06:00')], $this->policy())[4]['modelled_break_minutes']);
    }

    public function testCoreModelDeductionDoesNotAlterOutsideIntervals(): void
    {
        $calculator = new WorkTimeWindowCalculator();
        $policy = ['windows' => [1 => [['start' => '09:00', 'end' => '15:30']]], 'timezone' => 'Europe/Berlin'];
        $work = [['start' => '2026-11-02 08:00', 'end' => '2026-11-02 16:00']];
        $before = $calculator->calculate($work, [], $policy, '2026-11-02', [], 0);
        $after = $calculator->calculate($work, [], $policy, '2026-11-02', [], 45, [], 45);
        self::assertSame(345, $after['inside_window_minutes']);
        self::assertSame(435, $after['actual_work_minutes']);
        self::assertSame($before['outside_segments'], $after['outside_segments']);
        self::assertSame($before['outside_pending_minutes'], $after['outside_pending_minutes']);
        self::assertSame(0, $after['documented_break_minutes']);
        self::assertTrue($after['pause_timing_unverified']);
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($work, [], ['windows' => [], 'timezone' => 'Europe/Berlin'], '2026-11-02', [], 45, [], 45);
    }

    public function testKnownContinuousWorkViolationIsNotHiddenWhenNoModelPartRemains(): void
    {
        $entry = $this->entry(1, '08:00', '17:30', [['break_started_at' => '2026-11-02 08:00', 'break_ended_at' => '2026-11-02 09:00']]);
        $values = (new AutomaticPauseCalculator())->allocate([$entry], $this->policy())[1];
        self::assertSame(0, $values['modelled_break_minutes']);
        $assessment = (new PauseAssessmentCalculator())->assess([$entry + $values], $this->policy());
        self::assertSame('needs_clarification', $assessment['calculation_status']);
        self::assertTrue($assessment['continuous_work_limit_exceeded']);
    }
}
