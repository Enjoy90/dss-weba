<?php

namespace Database\Factories;

use App\Models\Material;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'BHN-'.fake()->unique()->numerify('####'),
            'name' => fake()->unique()->words(2, true),
            'unit' => fake()->randomElement(['meter', 'kg', 'gulung', 'pasang']),
            'lead_time_days' => fake()->numberBetween(2, 20),
            'minimum_stock' => 0,
            'stock_quantity' => 0,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /**
     * Starting stock written straight into the column. Use MaterialStock when a movement should be recorded too.
     */
    public function stock(float $quantity): static
    {
        return $this->state(fn (array $attributes) => ['stock_quantity' => $quantity]);
    }
}
