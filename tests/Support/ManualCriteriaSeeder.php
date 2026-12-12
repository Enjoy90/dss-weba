<?php

namespace Tests\Support;

use App\Enums\CriterionDirection;
use App\Enums\ValueSource;
use App\Models\Criterion;
use Database\Seeders\CriteriaSeeder;

/**
 * The seven criteria with C3, C4, and C5 typed by hand, the way the app worked before version 1.6. Tests that
 * exercise the evaluation, the workflow, reports, and the matrix with typed values use this, so they keep
 * proving that mechanism for a criterion with a manual source. The automatic C3 to C5 have their own tests.
 */
class ManualCriteriaSeeder extends CriteriaSeeder
{
    public function run(): void
    {
        parent::run();

        $c3 = Criterion::query()->where('code', 'C3')->firstOrFail();

        Criterion::query()->whereKey($c3->id)->update(['name' => 'Ketersediaan bahan baku', 'unit' => 'persen', 'direction' => CriterionDirection::HigherFirst->value, 'value_source' => ValueSource::Manual->value]);

        foreach ([[5, '100 persen', 100, null], [4, '75 sampai kurang dari 100 persen', 75, 100], [3, '50 sampai kurang dari 75 persen', 50, 75], [2, '25 sampai kurang dari 50 persen', 25, 50], [1, 'Kurang dari 25 persen', null, 25]] as [$score, $label, $lower, $upper]) {
            $c3->scales()->where('score', $score)->update(['label' => $label, 'lower_bound' => $lower, 'upper_bound' => $upper]);
        }

        Criterion::query()->whereIn('code', ['C4', 'C5'])->update(['value_source' => ValueSource::Manual->value]);
    }
}
