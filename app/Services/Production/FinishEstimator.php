<?php

namespace App\Services\Production;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Estimates when each order finishes if the orders are worked in rank order with the people present (PRD 7.12).
 * The estimate is an early warning. It never changes a score or a rank.
 *
 * For every step the load of an order is added to the load of all orders above it. The days of a step are that
 * cumulative load divided by what the step can do in a day, rounded up, and the order needs as many working days as its
 * slowest step. Steps run side by side, and the latest attendance is assumed to hold for the coming days.
 *
 * @phpstan-type Load array{stage_id: int, name: string, hours: float, workers: int}
 * @phpstan-type Estimate array{state: string, reason: ?string, work_days: ?int, finish_date: ?string, late_days: int, bottleneck: ?string}
 */
final class FinishEstimator
{
    public const OK = 'ok';

    public const UNKNOWN = 'unknown';

    private const MAX_DAYS = 3650;

    /**
     * The load an order puts on each step, in person hours, or null when the product has no standard times.
     *
     * @return array<int, Load>|null
     */
    public static function loadsFrom(OrderFigures $figures): ?array
    {
        if (! $figures->hasStageTimes) {
            return null;
        }

        return array_values(array_map(fn (array $row): array => [
            'stage_id' => (int) $row['stage_id'],
            'name' => (string) $row['name'],
            'hours' => round($row['remaining'] * $row['minutes'] / 60, 4),
            'workers' => (int) $row['workers'],
        ], $figures->stageRows));
    }

    /**
     * @param  array<int|string, array{loads: array<int, Load>|null, deadline: string}>  $queue  in rank order, keyed by anything unique
     * @param  array<int, int>  $workDays  ISO weekday numbers
     * @return array<int|string, Estimate>
     */
    public function estimate(CarbonInterface $from, array $queue, int $hoursPerDay, array $workDays): array
    {
        $start = Carbon::instance($from)->startOfDay();
        $cumulative = [];
        $workers = [];
        $names = [];
        $results = [];

        foreach ($queue as $key => $entry) {
            $loads = $entry['loads'];

            if ($loads === null) {
                $results[$key] = $this->unknown('Produk belum punya waktu baku di semua tahap, jadi belum bisa diperkirakan.');

                continue;
            }

            foreach ($loads as $load) {
                $cumulative[$load['stage_id']] = ($cumulative[$load['stage_id']] ?? 0.0) + $load['hours'];
                $workers[$load['stage_id']] = $load['workers'];
                $names[$load['stage_id']] = $load['name'];
            }

            $days = 0;
            $bottleneck = null;
            $idle = null;

            foreach ($cumulative as $stageId => $hours) {
                if ($hours <= 0) {
                    continue;
                }

                $capacity = $workers[$stageId] * $hoursPerDay;

                if ($capacity <= 0) {
                    $idle ??= $names[$stageId];

                    continue;
                }

                $needed = (int) ceil(round($hours / $capacity, 6));

                if ($needed > $days) {
                    $days = $needed;
                    $bottleneck = $names[$stageId];
                }
            }

            if ($idle !== null) {
                $results[$key] = $this->unknown('Tahap '.$idle.' belum punya pekerja hadir, jadi belum bisa diperkirakan.');

                continue;
            }

            $finish = $this->workingDay($start, $days, $workDays);
            $deadline = Carbon::parse($entry['deadline'])->startOfDay();

            $results[$key] = [
                'state' => self::OK,
                'reason' => null,
                'work_days' => $days,
                'finish_date' => $finish->toDateString(),
                'late_days' => $finish->gt($deadline) ? (int) $deadline->diffInDays($finish) : 0,
                'bottleneck' => $bottleneck,
            ];
        }

        return $results;
    }

    /**
     * The date of the n-th working day counted from the start date, which counts as day one when it is a working day.
     * Zero days means there is nothing left to do, so the start date itself.
     *
     * @param  array<int, int>  $workDays
     */
    public function workingDay(Carbon $start, int $days, array $workDays): Carbon
    {
        if ($days <= 0 || $workDays === []) {
            return $start->copy();
        }

        $date = $start->copy();
        $counted = 0;

        for ($step = 0; $step < self::MAX_DAYS; $step++) {
            if (in_array($date->dayOfWeekIso, $workDays, true)) {
                $counted++;

                if ($counted === $days) {
                    return $date;
                }
            }

            $date->addDay();
        }

        return $date;
    }

    /**
     * @return Estimate
     */
    private function unknown(string $reason): array
    {
        return ['state' => self::UNKNOWN, 'reason' => $reason, 'work_days' => null, 'finish_date' => null, 'late_days' => 0, 'bottleneck' => null];
    }
}
