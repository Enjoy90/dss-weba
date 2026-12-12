<?php

namespace Database\Factories;

use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\ProductMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductMaterial>
 */
class ProductMaterialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'material_id' => Material::factory(),
            'production_stage_id' => ProductionStage::factory(),
            'quantity_per_unit' => fake()->randomFloat(4, 0.01, 2),
        ];
    }
}
