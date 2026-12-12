<?php

namespace Database\Seeders;

use App\Models\ProductionStage;
use Illuminate\Database\Seeder;

/**
 * The five steps of making a shoe, as given by the company on 7 December 2026 (PRD 7.8).
 * The number of fixed workers is a sample figure until the company gives the real one (K-20).
 */
class ProductionStageSeeder extends Seeder
{
    public function run(): void
    {
        $stages = [
            ['STI', 'Stitching', 'Penjahitan komponen upper sepatu', 30],
            ['STR', 'Strobel', 'Penyatuan upper dengan insole memakai jahitan strobel', 8],
            ['ASM', 'Assembling', 'Pembentukan upper memakai last dan persiapan sebelum inject', 12],
            ['INJ', 'Inject', 'Injeksi material sol langsung ke bagian upper', 6],
            ['FIN', 'Finishing', 'Pembersihan, perapian, QC, dan packing', 8],
        ];

        foreach ($stages as $index => [$code, $name, $description, $workers]) {
            ProductionStage::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'description' => $description, 'sort' => $index + 1, 'default_workers' => $workers, 'is_active' => true],
            );
        }
    }
}
