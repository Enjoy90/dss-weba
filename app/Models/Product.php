<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'category', 'unit_price', 'is_active'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ProductionOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class);
    }

    /**
     * @return HasMany<ProductStageTime, $this>
     */
    public function stageTimes(): HasMany
    {
        return $this->hasMany(ProductStageTime::class);
    }

    /**
     * @return HasMany<ProductMaterial, $this>
     */
    public function materialLines(): HasMany
    {
        return $this->hasMany(ProductMaterial::class);
    }

    /**
     * Whether the product has a list of materials (PRD F04). Without it the material readiness of an order
     * cannot be worked out.
     */
    public function hasMaterialList(): bool
    {
        return $this->materialLines()->exists();
    }

    /**
     * Minutes of one person to make one pair, over all steps.
     */
    public function totalStandardMinutes(): float
    {
        return (float) $this->stageTimes()->sum('minutes_per_unit');
    }

    /**
     * True when every active step has a standard time and at least one of them is above zero. Without this the
     * remaining work and the progress of an order cannot be worked out (PRD F04).
     */
    public function hasCompleteStageTimes(): bool
    {
        $activeIds = ProductionStage::query()->active()->pluck('id');

        if ($activeIds->isEmpty()) {
            return false;
        }

        $times = $this->stageTimes()->whereIn('production_stage_id', $activeIds)->pluck('minutes_per_unit', 'production_stage_id');

        return $times->count() === $activeIds->count() && $times->sum() > 0;
    }
}
