<?php

use App\Models\Customer;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionStage;
use App\Models\ProductMaterial;
use App\Models\ProductStageTime;
use Database\Seeders\ProductionStageSeeder;
use Illuminate\Support\Collection;

/**
 * The sample factory of PRD 7.8, 7.9, and 11.8: five steps, product KTS-01 with its standard times
 * (20, 8, 12, 5, 8 minutes) and its materials per pair, and the starting stock of the examples.
 *
 * @return array{stages: Collection<string, ProductionStage>, product: Product, materials: array<string, Material>}
 */
function buildProductionWorld(bool $withStock = true): array
{
    test()->seed(ProductionStageSeeder::class);

    $stages = ProductionStage::query()->ordered()->get()->keyBy('code');
    $product = Product::factory()->create(['code' => 'KTS-01', 'name' => 'Sepatu Kulit KTS-01', 'unit_price' => 185000]);

    foreach (['STI' => 20, 'STR' => 8, 'ASM' => 12, 'INJ' => 5, 'FIN' => 8] as $code => $minutes) {
        ProductStageTime::factory()->create(['product_id' => $product->id, 'production_stage_id' => $stages[$code]->id, 'minutes_per_unit' => $minutes]);
    }

    $materials = [];

    foreach ([
        'KULIT' => ['Kulit sintetis', 'meter', 14, 400, 'STI', 0.25],
        'BENANG' => ['Benang jahit', 'gulung', 3, 30, 'STI', 0.01],
        'INSOLE' => ['Insole kain strobel', 'pasang', 7, 1000, 'STR', 1],
        'PU' => ['Compound PU sol', 'kg', 10, 300, 'INJ', 0.35],
    ] as $code => [$name, $unit, $lead, $stock, $stageCode, $perPair]) {
        $materials[$code] = Material::factory()->create([
            'code' => $code, 'name' => $name, 'unit' => $unit, 'lead_time_days' => $lead, 'stock_quantity' => $withStock ? $stock : 0,
        ]);

        ProductMaterial::factory()->create([
            'product_id' => $product->id, 'material_id' => $materials[$code]->id, 'production_stage_id' => $stages[$stageCode]->id, 'quantity_per_unit' => $perPair,
        ]);
    }

    return compact('stages', 'product', 'materials');
}

/**
 * @param  array<string, mixed>  $state
 */
function worldOrder(Product $product, int $quantity = 1200, array $state = []): ProductionOrder
{
    return ProductionOrder::factory()->create($state + [
        'customer_id' => Customer::factory(),
        'product_id' => $product->id,
        'quantity' => $quantity,
        'order_date' => today()->subDays(10),
        'deadline_date' => today()->addDays(10),
    ]);
}
