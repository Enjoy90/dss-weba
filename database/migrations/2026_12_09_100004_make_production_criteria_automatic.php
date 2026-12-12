<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * C3, C4, and C5 are worked out from the production data instead of being typed (PRD 7.4). Only criteria that
 * still have the old manual setup are changed, so a criterion the company has already adapted is left alone.
 * C3 also changes from the percent of materials available to the days until they are complete.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('criteria')->where('code', 'C4')->where('value_source', 'manual')->where('unit', 'jam')
            ->update(['value_source' => 'remaining_work', 'updated_at' => now()]);

        DB::table('criteria')->where('code', 'C5')->where('value_source', 'manual')->where('unit', 'persen')
            ->update(['value_source' => 'progress', 'updated_at' => now()]);

        $c3 = DB::table('criteria')->where('code', 'C3')->where('value_source', 'manual')->where('unit', 'persen')->first();

        if ($c3 === null) {
            return;
        }

        DB::table('criteria')->where('id', $c3->id)->update([
            'name' => 'Kesiapan bahan baku',
            'unit' => 'hari',
            'direction' => 'lower_first',
            'value_source' => 'material_readiness',
            'updated_at' => now(),
        ]);

        DB::table('criterion_scales')->where('criterion_id', $c3->id)->delete();

        foreach ([
            [5, 'Bahan siap (kurang dari 1 hari)', null, 1],
            [4, '1 sampai kurang dari 4 hari', 1, 4],
            [3, '4 sampai kurang dari 8 hari', 4, 8],
            [2, '8 sampai kurang dari 15 hari', 8, 15],
            [1, '15 hari ke atas', 15, null],
        ] as [$score, $label, $lower, $upper]) {
            DB::table('criterion_scales')->insert([
                'criterion_id' => $c3->id, 'score' => $score, 'label' => $label, 'lower_bound' => $lower, 'upper_bound' => $upper,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('criteria')->whereIn('code', ['C3', 'C4', 'C5'])
            ->whereIn('value_source', ['material_readiness', 'remaining_work', 'progress'])
            ->update(['value_source' => 'manual', 'updated_at' => now()]);
    }
};
