<?php

namespace App\Services\Production;

use App\Models\ActivityLog;
use App\Models\ProductionStage;
use App\Models\StageAttendance;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Records the workers present at each step for one day (PRD F19). A step has one count per day, so recording
 * again for the same day replaces it. One row in the activity log is written for each call that changes something.
 */
class AttendanceRecorder
{
    public const MAX_WORKERS = 999;

    /**
     * @param  array<int, int|string|null>  $counts  workers present, keyed by stage id. An empty value leaves that step as it is.
     * @return int the number of steps whose count changed
     */
    public function record(CarbonInterface $date, array $counts, User $by): int
    {
        Gate::forUser($by)->authorize('create', StageAttendance::class);

        $day = Carbon::instance($date)->startOfDay();

        if ($day->gt(today())) {
            throw ValidationException::withMessages(['date' => 'Tanggal kehadiran tidak boleh melewati hari ini.']);
        }

        $counts = array_filter($counts, fn (mixed $count): bool => $count !== null && $count !== '');

        if ($counts === []) {
            throw ValidationException::withMessages(['counts' => 'Isi jumlah pekerja hadir untuk minimal satu tahap.']);
        }

        $stages = ProductionStage::query()->active()->whereIn('id', array_keys($counts))->get()->keyBy('id');
        $errors = [];

        foreach ($counts as $stageId => $count) {
            if (! $stages->has($stageId)) {
                $errors["counts.{$stageId}"] = 'Tahap tidak dikenal atau tidak aktif.';
            } elseif (filter_var($count, FILTER_VALIDATE_INT) === false || (int) $count < 0 || (int) $count > self::MAX_WORKERS) {
                $errors["counts.{$stageId}"] = 'Jumlah pekerja hadir untuk '.$stages[$stageId]->name.' harus bilangan bulat 0 sampai '.self::MAX_WORKERS.'.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($day, $counts, $stages, $by): int {
            $old = [];
            $new = [];

            foreach ($counts as $stageId => $count) {
                $count = (int) $count;
                $record = StageAttendance::query()->firstOrNew(['production_stage_id' => $stageId, 'work_date' => $day->toDateString()]);

                if ($record->exists && $record->workers_present === $count) {
                    continue;
                }

                $old[$stages[$stageId]->code] = $record->exists ? $record->workers_present : null;
                $new[$stages[$stageId]->code] = $count;

                $record->fill(['workers_present' => $count, 'recorded_by' => $by->id])->save();
            }

            if ($new !== []) {
                ActivityLog::record('attendance.recorded', null, $old + ['date' => $day->toDateString()], $new + ['date' => $day->toDateString()], $by);
            }

            return count($new);
        });
    }
}
