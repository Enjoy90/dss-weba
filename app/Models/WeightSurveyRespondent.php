<?php

namespace App\Models;

use Database\Factories\WeightSurveyRespondentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

#[Fillable(['weight_survey_id', 'name', 'position'])]
class WeightSurveyRespondent extends Model
{
    /** @use HasFactory<WeightSurveyRespondentFactory> */
    use HasFactory;

    /**
     * The answers that belong to the given criteria, one per criterion.
     *
     * @param  Collection<int, Criterion>  $criteria
     * @return Collection<int, WeightSurveyAnswer>
     */
    public function answersFor(Collection $criteria): Collection
    {
        return $this->answers->whereIn('criterion_id', $criteria->pluck('id'));
    }

    /**
     * @return BelongsTo<WeightSurvey, $this>
     */
    public function survey(): BelongsTo
    {
        return $this->belongsTo(WeightSurvey::class, 'weight_survey_id');
    }

    /**
     * @return HasMany<WeightSurveyAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(WeightSurveyAnswer::class);
    }
}
