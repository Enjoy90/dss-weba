<?php

namespace Database\Factories;

use App\Enums\MovementType;
use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaterialMovement>
 */
class MaterialMovementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'material_id' => Material::factory(),
            'type' => MovementType::Receipt,
            'quantity' => fake()->numberBetween(10, 500),
            'movement_date' => today(),
            'production_output_id' => null,
            'reason' => null,
            'recorded_by' => User::factory()->manager(),
        ];
    }
}
