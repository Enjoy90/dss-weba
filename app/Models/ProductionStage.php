<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Database\Factories\ProductionStageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One step of making a shoe (PRD 7.8). The order of the steps follows the sort column and is also the order
 * in which output is recorded: a step cannot be ahead of the one before it.
 */
#[Fillable(['code', 'name', 'description', 'sort', 'default_workers', 'is_active'])]
class ProductionStage extends Model
{
    /** @use HasFactory<ProductionStageFactory> */
    use HasFactory, LogsActivity;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'default_workers' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected function activityPrefix(): string
    {
        return 'stage';
    }

    /**
     * @return HasMany<StageAttendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(StageAttendance::class);
    }

    /**
     * @param  Builder<ProductionStage>  $query
     * @return Builder<ProductionStage>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<ProductionStage>  $query
     * @return Builder<ProductionStage>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }
}
