<?php

namespace App\Services\Weights;

use App\Models\ActivityLog;
use App\Models\Criterion;
use App\Models\User;
use App\Models\WeightSurvey;
use App\Models\WeightSurveyRespondent;
use App\Services\CriterionWeights;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Turns the answers of a weight survey into criterion weights (PRD 7.11). The importance of a criterion is the average
 * of the respondents, and the weight is that average divided by the sum of the averages.
 */
class WeightSurveys
{
    /**
     * The active criteria a survey asks about.
     *
     * @return Collection<int, Criterion>
     */
    public function criteria(): Collection
    {
        return Criterion::query()->active()->ordered()->get();
    }

    /**
     * Saves one respondent with the importance of every active criterion.
     *
     * @param  array<int, int|string|null>  $answers  importance 1 to 5 keyed by criterion id
     */
    public function saveRespondent(WeightSurvey $survey, ?WeightSurveyRespondent $respondent, string $name, string $position, array $answers, User $by): WeightSurveyRespondent
    {
        Gate::forUser($by)->authorize('update', $survey);

        $name = trim($name);
        $position = trim($position);

        if ($name === '' || $position === '') {
            throw ValidationException::withMessages(['name' => 'Nama dan jabatan responden wajib diisi.']);
        }

        $criteria = $this->criteria();

        foreach ($criteria as $criterion) {
            $value = $answers[$criterion->id] ?? null;

            if (! is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > 5) {
                throw ValidationException::withMessages(['answers' => "Tingkat kepentingan {$criterion->code} harus diisi antara 1 dan 5."]);
            }
        }

        return DB::transaction(function () use ($survey, $respondent, $name, $position, $answers, $criteria, $by): WeightSurveyRespondent {
            $respondent ??= new WeightSurveyRespondent(['weight_survey_id' => $survey->id]);
            $respondent->fill(['name' => $name, 'position' => $position])->save();

            foreach ($criteria as $criterion) {
                $respondent->answers()->updateOrCreate(['criterion_id' => $criterion->id], ['importance' => (int) $answers[$criterion->id]]);
            }

            $respondent->answers()->whereNotIn('criterion_id', $criteria->pluck('id'))->delete();

            ActivityLog::record('weight_survey.respondent_saved', $survey, null, ['name' => $name, 'position' => $position], $by);

            return $respondent;
        });
    }

    /**
     * Average importance (k) of each active criterion, keyed by criterion id. Null while nobody answered it.
     *
     * @return array<int, float|null>
     */
    public function averages(WeightSurvey $survey): array
    {
        $sums = DB::table('weight_survey_answers')
            ->join('weight_survey_respondents', 'weight_survey_respondents.id', '=', 'weight_survey_answers.weight_survey_respondent_id')
            ->where('weight_survey_respondents.weight_survey_id', $survey->id)
            ->groupBy('weight_survey_answers.criterion_id')
            ->selectRaw('weight_survey_answers.criterion_id as criterion_id, avg(weight_survey_answers.importance) as average')
            ->pluck('average', 'criterion_id');

        $averages = [];

        foreach ($this->criteria() as $criterion) {
            $averages[$criterion->id] = isset($sums[$criterion->id]) ? round((float) $sums[$criterion->id], 4) : null;
        }

        return $averages;
    }

    /**
     * Weight of each active criterion as basis points keyed by criterion id, with the total exactly 10.000.
     *
     * @return array<int, int>
     */
    public function weights(WeightSurvey $survey): array
    {
        $criteria = $this->criteria();
        $averages = $this->averages($survey);

        $criteria->each(fn (Criterion $criterion) => $criterion->importance = (float) ($averages[$criterion->id] ?? 0));

        return CriterionWeights::basisPointsFromImportance($criteria);
    }

    /**
     * Why the survey cannot be applied yet, or null when it can.
     */
    public function blockedReason(WeightSurvey $survey): ?string
    {
        if ($survey->isApplied()) {
            return 'Survei ini sudah diterapkan dan tidak dapat diubah.';
        }

        $criteria = $this->criteria();

        if ($criteria->count() < 2) {
            return 'Minimal dua kriteria harus aktif.';
        }

        $respondents = $survey->respondents()->with('answers')->get();

        if ($respondents->isEmpty()) {
            return 'Belum ada responden. Tambahkan minimal satu responden.';
        }

        $incomplete = $respondents->filter(fn (WeightSurveyRespondent $respondent): bool => $respondent->answersFor($criteria)->count() < $criteria->count());

        if ($incomplete->isNotEmpty()) {
            return 'Jawaban belum lengkap untuk '.$incomplete->pluck('name')->implode(', ').'. Setiap responden harus mengisi semua kriteria aktif.';
        }

        return null;
    }

    /**
     * Fills the importance of the active criteria with the survey averages. The weights then follow the importance.
     */
    public function apply(WeightSurvey $survey, User $by): void
    {
        Gate::forUser($by)->authorize('apply', $survey);

        $reason = $this->blockedReason($survey);

        if ($reason !== null) {
            throw ValidationException::withMessages(['survey' => $reason]);
        }

        DB::transaction(function () use ($survey, $by): void {
            $criteria = $this->criteria();
            $averages = $this->averages($survey);
            $old = [];
            $new = [];

            foreach ($criteria as $criterion) {
                $old[$criterion->code] = rtrim(rtrim(number_format((float) $criterion->importance, 4, ',', ''), '0'), ',').' (bobot '.CriterionWeights::formatPoints((int) round((float) $criterion->weight * CriterionWeights::TOTAL)).')';
            }

            foreach ($criteria as $criterion) {
                $criterion->update(['importance' => $averages[$criterion->id]]);
            }

            CriterionWeights::useImportance();

            foreach (Criterion::query()->active()->ordered()->get() as $criterion) {
                $new[$criterion->code] = rtrim(rtrim(number_format((float) $criterion->importance, 4, ',', ''), '0'), ',').' (bobot '.CriterionWeights::formatPoints((int) round((float) $criterion->weight * CriterionWeights::TOTAL)).')';
            }

            $survey->forceFill(['status' => WeightSurvey::APPLIED, 'applied_by' => $by->id, 'applied_at' => now()])->save();

            ActivityLog::record('weight_survey.applied', $survey, $old, $new + ['survey' => $survey->name], $by);
        });
    }
}
