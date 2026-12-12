<?php

namespace Database\Factories;

use App\Models\WeightSurvey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WeightSurvey>
 */
class WeightSurveyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Survei bobot '.fake()->unique()->numerify('####'),
            'survey_date' => today()->toDateString(),
            'status' => WeightSurvey::OPEN,
        ];
    }
}
