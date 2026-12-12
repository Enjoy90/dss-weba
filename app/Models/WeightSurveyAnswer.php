<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['weight_survey_respondent_id', 'criterion_id', 'importance'])]
class WeightSurveyAnswer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'importance' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<WeightSurveyRespondent, $this>
     */
    public function respondent(): BelongsTo
    {
        return $this->belongsTo(WeightSurveyRespondent::class, 'weight_survey_respondent_id');
    }

    /**
     * @return BelongsTo<Criterion, $this>
     */
    public function criterion(): BelongsTo
    {
        return $this->belongsTo(Criterion::class);
    }
}
