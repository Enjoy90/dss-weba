<?php

namespace Database\Factories;

use App\Models\WeightSurvey;
use App\Models\WeightSurveyRespondent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WeightSurveyRespondent>
 */
class WeightSurveyRespondentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'weight_survey_id' => WeightSurvey::factory(),
            'name' => fake()->name(),
            'position' => fake()->randomElement(['Pimpinan', 'Manajer Produksi', 'PPIC', 'Supervisor']),
        ];
    }
}
