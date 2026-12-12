<?php

namespace Database\Seeders;

use App\Models\Criterion;
use App\Models\User;
use App\Models\WeightSurvey;
use App\Services\Weights\WeightSurveys;
use Illuminate\Database\Seeder;

/**
 * The four respondents of the example in PRD 11.8. The survey is left open on purpose, so applying it can be tried
 * from the screen. Until then the criteria keep their starting weights.
 */
class DemoSurveySeeder extends Seeder
{
    /**
     * Importance per respondent in the order C1 to C7.
     *
     * @var array<int, array{name: string, position: string, answers: array<int, int>}>
     */
    private const RESPONDENTS = [
        ['name' => 'Bapak Hendra', 'position' => 'Pimpinan', 'answers' => [5, 4, 4, 3, 3, 3, 3]],
        ['name' => 'Ibu Ratna', 'position' => 'Manajer Produksi', 'answers' => [5, 4, 3, 4, 3, 2, 3]],
        ['name' => 'Bapak Doni', 'position' => 'PPIC', 'answers' => [5, 3, 4, 3, 2, 3, 3]],
        ['name' => 'Bapak Slamet', 'position' => 'Supervisor', 'answers' => [4, 4, 4, 3, 3, 2, 2]],
    ];

    public function run(): void
    {
        $manager = User::query()->where('email', 'manajer@spk.test')->firstOrFail();
        $service = app(WeightSurveys::class);
        $codes = Criterion::query()->active()->ordered()->get()->keyBy('code');

        $survey = WeightSurvey::query()->create([
            'name' => 'Survei bobot contoh Desember '.today()->format('Y'),
            'survey_date' => today()->toDateString(),
            'status' => WeightSurvey::OPEN,
            'created_by' => $manager->id,
        ]);

        foreach (self::RESPONDENTS as $respondent) {
            $answers = [];

            foreach ($respondent['answers'] as $index => $importance) {
                $criterion = $codes->get('C'.($index + 1));

                if ($criterion !== null) {
                    $answers[$criterion->id] = $importance;
                }
            }

            $service->saveRespondent($survey, null, $respondent['name'], $respondent['position'], $answers, $manager);
        }
    }
}
