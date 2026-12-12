<?php

namespace Database\Factories;

use App\Models\ProductionStage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductionStage>
 */
class ProductionStageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->unique()->words(2, true),
            'description' => null,
            'sort' => fake()->unique()->numberBetween(100, 100000),
            'default_workers' => fake()->numberBetween(4, 30),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
