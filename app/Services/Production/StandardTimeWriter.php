<?php

namespace App\Services\Production;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\ProductStageTime;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Saves the standard time of a product per step (PRD F04). Every active step needs a value and zero means the
 * product skips that step, so a missing step is never mistaken for a fast one. One row in the activity log is
 * written for each call that changes something.
 */
class StandardTimeWriter
{
    public const MAX_MINUTES = 9999.99;

    /**
     * @param  array<int, int|float|string|null>  $minutes  minutes per pair, keyed by stage id
     * @return int the number of steps whose time changed
     */
    public function save(Product $product, array $minutes, User $by): int
    {
        Gate::forUser($by)->authorize('update', $product);

        $stages = ProductionStage::query()->active()->ordered()->get()->keyBy('id');
        $errors = [];

        foreach ($minutes as $stageId => $value) {
            if (! $stages->has($stageId)) {
                $errors["minutes.{$stageId}"] = 'Tahap tidak dikenal atau tidak aktif.';
            } elseif (! is_numeric($value) || (float) $value < 0 || (float) $value > self::MAX_MINUTES) {
                $errors["minutes.{$stageId}"] = 'Waktu baku '.$stages[$stageId]->name.' harus angka 0 sampai '.self::MAX_MINUTES.' menit.';
            }
        }

        foreach ($stages->keys()->diff(array_keys($minutes)) as $stageId) {
            $errors["minutes.{$stageId}"] = 'Waktu baku '.$stages[$stageId]->name.' wajib diisi. Isi 0 bila produk tidak melalui tahap ini.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($product, $minutes, $stages, $by): int {
            $existing = $product->stageTimes()->get()->keyBy('production_stage_id');
            $old = [];
            $new = [];

            foreach ($minutes as $stageId => $value) {
                $value = round((float) $value, 2);
                $row = $existing->get($stageId);

                if ($row !== null && (float) $row->minutes_per_unit === $value) {
                    continue;
                }

                $code = $stages[$stageId]->code;
                $old[$code] = $row === null ? null : (float) $row->minutes_per_unit;
                $new[$code] = $value;

                ProductStageTime::query()->updateOrCreate(
                    ['product_id' => $product->id, 'production_stage_id' => $stageId],
                    ['minutes_per_unit' => $value],
                );
            }

            if ($new !== []) {
                ActivityLog::record('product.stage_times_updated', $product, $old, $new, $by);
            }

            return count($new);
        });
    }
}
