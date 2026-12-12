<?php

namespace Database\Seeders;

use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionStage;
use App\Models\User;
use App\Services\Production\AttendanceRecorder;
use App\Services\Production\BillOfMaterialsWriter;
use App\Services\Production\MaterialStock;
use App\Services\Production\OutputRecorder;
use App\Services\Production\StandardTimeWriter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * The production data behind criteria C3, C4, and C5 for the demo orders: the five steps, a standard time per
 * product per step, the materials with their lead time and stock, the workers present per day, and the pairs
 * finished per step. Every figure goes through the same services the pages use, so the demo is built the way the
 * real data will be. The numbers are sample figures until the company gives the real ones (K-20).
 */
class DemoProductionSeeder extends Seeder
{
    /**
     * Standard minutes per pair, in the order Stitching, Strobel, Assembling, Inject, Finishing. Zero skips a step.
     *
     * @var array<string, array<int, float>>
     */
    private const STANDARD_MINUTES = [
        'PRD-001' => [22, 9, 12, 5, 8],
        'PRD-002' => [28, 10, 14, 6, 10],
        'PRD-003' => [10, 0, 8, 4, 6],
        'PRD-004' => [18, 8, 11, 5, 7],
    ];

    /**
     * Code => [name, unit, lead time in days, opening stock, minimum stock].
     *
     * @var array<string, array{0: string, 1: string, 2: int, 3: float, 4: float}>
     */
    private const MATERIALS = [
        'KLT-ASL' => ['Kulit asli sapi', 'meter', 21, 330, 60],
        'KLT-SIN' => ['Kulit sintetis', 'meter', 14, 1400, 200],
        'LIN-KNN' => ['Lining kain', 'meter', 5, 400, 80],
        'BNG-JHT' => ['Benang jahit', 'gulung', 3, 52, 10],
        'STL-CAP' => ['Steel toe cap', 'pasang', 18, 800, 700],
        'INS-STR' => ['Insole kain strobel', 'pasang', 7, 4400, 400],
        'PU-SOL' => ['Compound PU sol', 'kg', 10, 1700, 150],
        'BOX-PCK' => ['Kardus packing', 'buah', 4, 5500, 300],
    ];

    /**
     * Product => lines of [material, step code, quantity per pair]. Sandal Kulit Wanita has no list yet on purpose,
     * so the demo also shows an order whose material readiness cannot be worked out.
     *
     * @var array<string, array<int, array{0: string, 1: string, 2: float}>>
     */
    private const BILL_OF_MATERIALS = [
        'PRD-001' => [
            ['KLT-ASL', 'STI', 0.28], ['LIN-KNN', 'STI', 0.1], ['BNG-JHT', 'STI', 0.01],
            ['INS-STR', 'STR', 1], ['PU-SOL', 'INJ', 0.35], ['BOX-PCK', 'FIN', 1],
        ],
        'PRD-002' => [
            ['KLT-SIN', 'STI', 0.3], ['BNG-JHT', 'STI', 0.012], ['STL-CAP', 'ASM', 1],
            ['INS-STR', 'STR', 1], ['PU-SOL', 'INJ', 0.45], ['BOX-PCK', 'FIN', 1],
        ],
        'PRD-004' => [
            ['KLT-SIN', 'STI', 0.22], ['BNG-JHT', 'STI', 0.008],
            ['INS-STR', 'STR', 1], ['PU-SOL', 'INJ', 0.3], ['BOX-PCK', 'FIN', 1],
        ],
    ];

    /**
     * Workers present per step in the order Stitching, Strobel, Assembling, Inject, Finishing, for the days before
     * today (oldest first), and today. Today Stitching is short of people, which is what the demo should show.
     *
     * @var array<int, array<int, int>>
     */
    private const ATTENDANCE = [
        [27, 8, 12, 6, 8],
        [29, 8, 12, 5, 8],
        [28, 7, 12, 6, 8],
        [30, 8, 11, 6, 8],
        [28, 8, 12, 6, 8],
        [29, 8, 11, 6, 8],
        [30, 8, 12, 6, 7],
        [27, 7, 12, 5, 8],
        [28, 8, 12, 6, 8],
        [30, 8, 12, 6, 8],
        [26, 8, 10, 6, 8],
        [29, 7, 12, 6, 8],
        [28, 8, 12, 6, 8],
    ];

    private const ATTENDANCE_TODAY = [15, 8, 11, 5, 8];

    /**
     * Order index (the row in DemoOrderSeeder), then days since the last output and the share of the quantity
     * finished per step: Stitching, Strobel, Assembling, Inject, Finishing. Orders not listed here have no output yet.
     *
     * @var array<int, array{0: int, 1: array<int, float>}>
     */
    private const PROGRESS = [
        4 => [1, [1.0, 0.9, 0.7, 0.5, 0.3]],
        5 => [4, [0.8, 0.6, 0.4, 0.2, 0.0]],
        6 => [5, [0.7, 0.5, 0.3, 0.0, 0.0]],
        7 => [1, [0.6, 0.0, 0.4, 0.2, 0.0]],
        8 => [0, [0.4, 0.2, 0.0, 0.0, 0.0]],
        9 => [4, [0.3, 0.0, 0.0, 0.0, 0.0]],
    ];

    public function run(): void
    {
        $manager = User::query()->where('email', 'manajer@spk.test')->firstOrFail();
        $supervisor = User::query()->where('email', 'supervisor@spk.test')->firstOrFail();

        $this->call(ProductionStageSeeder::class);

        $stages = ProductionStage::query()->ordered()->get();

        $this->seedStandardTimes($stages, $manager);
        $this->seedMaterials($stages, $manager);
        $this->seedAttendance($stages, $manager);
        $this->seedOutputs($stages, $supervisor, $manager);
    }

    /**
     * @param  Collection<int, ProductionStage>  $stages
     */
    private function seedStandardTimes($stages, User $by): void
    {
        $writer = app(StandardTimeWriter::class);

        foreach (self::STANDARD_MINUTES as $code => $minutes) {
            $product = Product::query()->where('code', $code)->firstOrFail();

            $writer->save($product, $stages->pluck('id')->combine($minutes)->all(), $by);
        }
    }

    /**
     * @param  Collection<int, ProductionStage>  $stages
     */
    private function seedMaterials($stages, User $by): void
    {
        $stock = app(MaterialStock::class);

        foreach (self::MATERIALS as $code => [$name, $unit, $lead, $opening, $minimum]) {
            $material = Material::query()->create([
                'code' => $code, 'name' => $name, 'unit' => $unit, 'lead_time_days' => $lead, 'minimum_stock' => $minimum, 'is_active' => true,
            ]);

            $stock->receive($material, $opening, today()->subDays(30), 'Saldo awal', $by);
        }

        $stock->adjustTo(Material::query()->where('code', 'BNG-JHT')->firstOrFail(), 48, today()->subDays(12), 'Selisih hasil hitung stok di gudang', $by);
        $stock->receive(Material::query()->where('code', 'INS-STR')->firstOrFail(), 500, today()->subDays(6), 'Kiriman supplier', $by);

        $writer = app(BillOfMaterialsWriter::class);
        $materials = Material::query()->pluck('id', 'code');
        $stageIds = $stages->pluck('id', 'code');

        foreach (self::BILL_OF_MATERIALS as $productCode => $lines) {
            $product = Product::query()->where('code', $productCode)->firstOrFail();

            $writer->save($product, array_map(fn (array $line): array => [
                'material_id' => $materials[$line[0]],
                'production_stage_id' => $stageIds[$line[1]],
                'quantity_per_unit' => $line[2],
            ], $lines), $by);
        }
    }

    /**
     * @param  Collection<int, ProductionStage>  $stages
     */
    private function seedAttendance($stages, User $by): void
    {
        $recorder = app(AttendanceRecorder::class);
        $days = count(self::ATTENDANCE);

        foreach (self::ATTENDANCE as $index => $counts) {
            $recorder->record(today()->subDays($days - $index), $stages->pluck('id')->combine($counts)->all(), $by);
        }

        $recorder->record(today(), $stages->pluck('id')->combine(self::ATTENDANCE_TODAY)->all(), $by);
    }

    /**
     * The three finished orders get their full output written directly, because the recorder only accepts open orders.
     * The orders in progress go through the recorder, so their materials are taken from the stock the same way.
     *
     * @param  Collection<int, ProductionStage>  $stages
     */
    private function seedOutputs($stages, User $supervisor, User $manager): void
    {
        $recorder = app(OutputRecorder::class);
        $year = today()->format('Y');

        foreach (range(0, 2) as $index) {
            $order = $this->orderAt($year, $index);
            $route = $recorder->route($order);

            foreach ($route->values() as $step => $stage) {
                $order->outputs()->create([
                    'production_stage_id' => $stage->id,
                    'output_date' => $order->order_date->copy()->addDays(3 + $step),
                    'quantity' => $order->quantity,
                    'notes' => null,
                    'recorded_by' => $supervisor->id,
                ]);
            }

            $order->completed_quantity = $order->quantity;
            $order->save();
        }

        foreach (self::PROGRESS as $index => [$lastAgo, $shares]) {
            $order = $this->orderAt($year, $index);
            $route = $recorder->route($order);
            $lastDay = today()->subDays($lastAgo);
            $earlierDay = $lastDay->copy()->subDay();

            $totals = $stages->mapWithKeys(fn (ProductionStage $stage, int $step): array => [$stage->id => (int) round($order->quantity * $shares[$step])]);
            $firstShare = $totals->map(fn (int $total): int => intdiv($total, 2));

            foreach ([[$earlierDay, $firstShare], [$lastDay, $totals->map(fn (int $total, int $stageId): int => $total - $firstShare[$stageId])]] as [$day, $quantities]) {
                foreach ($route as $stage) {
                    if ($quantities[$stage->id] > 0 && $day->gte($order->order_date)) {
                        $recorder->record($order->fresh(), $stage, $day, $quantities[$stage->id], null, $supervisor);
                    }
                }
            }
        }
    }

    private function orderAt(string $year, int $index): ProductionOrder
    {
        return ProductionOrder::query()->where('number', sprintf('ORD-%s-%04d', $year, $index + 1))->firstOrFail();
    }
}
