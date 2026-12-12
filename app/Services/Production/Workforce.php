<?php

namespace App\Services\Production;

use App\Models\ProductionStage;
use App\Models\StageAttendance;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * How many workers each step has on a given day (PRD 7.8). The count recorded for the day is used. When the day has
 * none, the latest earlier count is carried forward, and when a step never had one, the fixed number of workers applies.
 */
final class Workforce
{
    public const RECORDED = 'recorded';

    public const CARRIED = 'carried';

    public const FIXED = 'fixed';

    /**
     * @param  array<int, array{present: int, source: string, date: ?Carbon}>  $byStage  keyed by stage id
     */
    public function __construct(private readonly array $byStage) {}

    public static function on(CarbonInterface $date): self
    {
        $day = Carbon::instance($date)->startOfDay();

        $latest = StageAttendance::query()
            ->whereDate('work_date', '<=', $day->toDateString())
            ->orderByDesc('work_date')
            ->get(['production_stage_id', 'work_date', 'workers_present'])
            ->unique('production_stage_id')
            ->keyBy('production_stage_id');

        $byStage = [];

        foreach (ProductionStage::query()->get(['id', 'default_workers']) as $stage) {
            $record = $latest->get($stage->id);

            $byStage[$stage->id] = match (true) {
                $record === null => ['present' => (int) $stage->default_workers, 'source' => self::FIXED, 'date' => null],
                $record->work_date->isSameDay($day) => ['present' => $record->workers_present, 'source' => self::RECORDED, 'date' => $record->work_date],
                default => ['present' => $record->workers_present, 'source' => self::CARRIED, 'date' => $record->work_date],
            };
        }

        return new self($byStage);
    }

    public function present(int $stageId): int
    {
        return $this->byStage[$stageId]['present'] ?? 0;
    }

    public function source(int $stageId): string
    {
        return $this->byStage[$stageId]['source'] ?? self::FIXED;
    }

    /**
     * The date the count was recorded, or null when it comes from the fixed number of workers.
     */
    public function recordedOn(int $stageId): ?Carbon
    {
        return $this->byStage[$stageId]['date'] ?? null;
    }
}
