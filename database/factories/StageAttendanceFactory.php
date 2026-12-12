<?php

namespace Database\Factories;

use App\Models\ProductionStage;
use App\Models\StageAttendance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StageAttendance>
 */
class StageAttendanceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'production_stage_id' => ProductionStage::factory(),
            'work_date' => today(),
            'workers_present' => fake()->numberBetween(4, 30),
            'recorded_by' => User::factory()->supervisor(),
        ];
    }
}
