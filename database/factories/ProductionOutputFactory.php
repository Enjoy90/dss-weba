<?php

namespace Database\Factories;

use App\Models\ProductionOrder;
use App\Models\ProductionOutput;
use App\Models\ProductionStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductionOutput>
 */
class ProductionOutputFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'production_order_id' => ProductionOrder::factory(),
            'production_stage_id' => ProductionStage::factory(),
            'output_date' => today(),
            'quantity' => fake()->numberBetween(10, 100),
            'notes' => null,
            'recorded_by' => User::factory()->supervisor(),
        ];
    }
}
