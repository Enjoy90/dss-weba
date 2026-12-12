<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\ProductStageTime;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductStageTime>
 */
class ProductStageTimeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'production_stage_id' => ProductionStage::factory(),
            'minutes_per_unit' => fake()->numberBetween(3, 25),
        ];
    }
}
