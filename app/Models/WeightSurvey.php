<?php

namespace App\Models;

use Database\Factories\WeightSurveyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A weight survey (PRD 7.11): the importance each respondent gives to every criterion. An applied survey can no
 * longer be changed, so the weights that came from it stay traceable.
 */
#[Fillable(['name', 'survey_date', 'status', 'created_by'])]
class WeightSurvey extends Model
{
    /** @use HasFactory<WeightSurveyFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const APPLIED = 'applied';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'survey_date' => 'date',
            'applied_at' => 'datetime',
        ];
    }

    public function isApplied(): bool
    {
        return $this->status === self::APPLIED;
    }

    /**
     * @return HasMany<WeightSurveyRespondent, $this>
     */
    public function respondents(): HasMany
    {
        return $this->hasMany(WeightSurveyRespondent::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function applier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }
}
